<?php

declare(strict_types=1);

namespace Tests\Unit\App\Commands;

use App\Commands\HarnessDrillCommand;
use Closure;
use CodeIgniter\CLI\Commands;
use Common\Contracts\EmailSenderInterface;
use Common\Harness\HarnessDrill;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Enums\ScanVerdict;
use Modules\Asset\Domain\ValueObjects\ScanOutcome;
use Modules\Asset\Domain\ValueObjects\ScanSubject;
use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Psr\Log\NullLogger;
use Tests\Support\TestCase;

/**
 * COMMAND-LEVEL lanes for `harness:drill` (HARN-06 + HARN-07
 * remediation): the CLI wrapper's exit wiring AND the target-isolation
 * seam. The command's public drillFactory seam (null in production =
 * the real configured adapter services) receives known drills here and
 * the EXACT exit codes are asserted: PASS → 0, any FAIL → 1,
 * SKIP-mix → 0 (PARTIAL honesty), the minio profile fails fast (exit
 * 1, the drill factory NEVER invoked) under a default posture, and —
 * HARN-07 — a remote/production TARGET (remote S3 endpoint, remote
 * clamd, remote SMTP relay, CI_ENVIRONMENT=production) is denied with
 * exit 1 before ANY drill factory is invoked, for both invocations.
 *
 * The posture AND target facts the gates read (asset.* / email.* /
 * CI_ENVIRONMENT) are FORCED through $_ENV with save/restore so the
 * lanes are deterministic regardless of the runner's environment.
 *
 * @covers HARNESS-06 HARNESS-07 (docs/audit/HARNESS/HARNESS-AUDIT.md)
 */
final class HarnessDrillCommandTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The default posture for every lane in this class: local
        // storage, noop scanner, log mail — and EMPTY target keys plus
        // a non-production CI environment, so every lane is
        // deterministic regardless of the runner's environment (the
        // isolation gate reads exactly these keys; HARN-07).
        $this->forceEnv([
            'CI_ENVIRONMENT'      => 'testing',
            'asset.storageAdapter' => 'local',
            'asset.scanner'        => 'noop',
            'email.SMTPHost'       => '',
            'email.SMTPPort'       => '',
            'asset.s3.endpoint'    => '',
            'asset.s3.bucket'      => '',
            'asset.s3.pathStyle'   => '',
            'asset.s3.useHttp'     => '',
            'asset.clamd.host'     => '',
            'asset.clamd.port'     => '',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $old) {
            if ($old === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $old;
            }
        }

        $this->savedEnv = [];

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Exit wiring: PASS / FAIL / SKIP-mix
    // ----------------------------------------------------------------

    public function testARunWhoseDrillsAllPassExitsZero(): void
    {
        $command = $this->command(fn (): HarnessDrill => $this->allGreenDrill());

        self::assertSame(0, $command->run([]));
    }

    public function testARunWithAFailingDrillExitsOne(): void
    {
        $command = $this->command(fn (): HarnessDrill => new HarnessDrill(
            new CommandStorageDouble(corruptRead: true),
            $this->eicarAwareScanner(),
            'clamd',
            new CommandMailerDouble(true),
            true,
        ));

        self::assertSame(1, $command->run([]));
    }

    public function testARunWithSkipsExitsZero(): void
    {
        $command = $this->command(fn (): HarnessDrill => new HarnessDrill(
            new CommandStorageDouble(),
            $this->eicarAwareScanner(),
            'noop', // scanner drill SKIP
            new CommandMailerDouble(true),
            false,  // mail drill SKIP
        ));

        // A SKIP is "nothing configured to drill" — honest, never a
        // failure: exit 0 (the PARTIAL summary says it; the exit code
        // does not punish it).
        self::assertSame(0, $command->run([]));
    }

    // ----------------------------------------------------------------
    // The minio profile gate (HARN-03) through the command wiring
    // ----------------------------------------------------------------

    public function testTheMinioProfileFailsFastAndNeverRunsTheDrills(): void
    {
        $invocations = 0;

        $command = $this->command(function () use (&$invocations): HarnessDrill {
            $invocations++;

            return $this->allGreenDrill();
        });

        // setUp forced the DEFAULT posture: local storage, noop
        // scanner, empty SMTP — the minio profile is NOT configured.
        self::assertSame(1, $command->run(['minio']), 'a not-configured profile must exit 1');
        self::assertSame(0, $invocations, 'fail-fast: the drill factory is never invoked under a not-configured profile');
    }

    public function testTheMinioProfileRunsTheDrillsWhenTheDocumentedLocalTargetsAreConfigured(): void
    {
        $this->forceDocumentedLocalTargets();

        $invocations = 0;

        $command = $this->command(function () use (&$invocations): HarnessDrill {
            $invocations++;

            return $this->allGreenDrill();
        });

        self::assertSame(0, $command->run(['minio']), 'the documented local target set runs the drills and exits 0 when green');
        self::assertSame(1, $invocations, 'the drill factory was invoked once');
    }

    // ----------------------------------------------------------------
    // HARN-07: local-target isolation through the command wiring
    // ----------------------------------------------------------------

    public function testTheMinioProfileWithARemoteS3EndpointNeverInvokesTheDrillFactory(): void
    {
        $this->forceDocumentedLocalTargets();
        $this->forceEnv(['asset.s3.endpoint' => 's3.eu-west-1.amazonaws.com']);

        $invocations = 0;

        $command = $this->command(function () use (&$invocations): HarnessDrill {
            $invocations++;

            return $this->allGreenDrill();
        });

        self::assertSame(1, $command->run(['minio']), 'a remote S3 target is TARGET_NOT_ISOLATED, exit 1');
        self::assertSame(0, $invocations, 'fail-closed: the drill factory is never invoked against a remote target');
    }

    /**
     * HARN-08 through the command wiring: a scheme-prefixed endpoint
     * (`http://127.0.0.1:9100`) is NOT the adapter's effective host —
     * the gate parses through the adapter's canonical bare host[:port]
     * contract and denies it for BOTH invocations; the drill factory
     * is never invoked (exit 1, TARGET_NOT_ISOLATED).
     */
    public function testASchemePrefixedEndpointNeverInvokesTheDrillFactory(): void
    {
        $this->forceDocumentedLocalTargets();
        $this->forceEnv(['asset.s3.endpoint' => 'http://127.0.0.1:9100']);

        foreach ([["minio"], []] as $params) {
            $invocations = 0;

            $command = $this->command(function () use (&$invocations): HarnessDrill {
                $invocations++;

                return $this->allGreenDrill();
            });

            self::assertSame(1, $command->run($params), sprintf(
                'a scheme-prefixed endpoint is not the canonical bare host[:port] target the transport would use — denied for the %s invocation',
                $params === [] ? 'default smoke run' : 'minio profile',
            ));
            self::assertSame(0, $invocations, 'fail-closed: the drill factory is never invoked for a non-canonical endpoint');
        }
    }

    public function testTheProductionEnvironmentIsRejectedBeforeAnyDrillFactoryRuns(): void
    {
        $this->forceDocumentedLocalTargets();
        $this->forceEnv(['CI_ENVIRONMENT' => 'production']);

        foreach ([["minio"], []] as $params) {
            $invocations = 0;

            $command = $this->command(function () use (&$invocations): HarnessDrill {
                $invocations++;

                return $this->allGreenDrill();
            });

            self::assertSame(1, $command->run($params), sprintf(
                'CI_ENVIRONMENT=production is denied for the %s invocation',
                $params === [] ? 'default smoke run' : 'minio profile',
            ));
            self::assertSame(0, $invocations, 'fail-closed: a production environment never runs a drill factory');
        }
    }

    public function testTheDefaultSmokeRunWithARemoteSmtpRelayNeverInvokesTheDrillFactory(): void
    {
        $this->forceEnv([
            'email.SMTPHost' => 'smtp.corp.example',
            'email.SMTPPort' => '25',
        ]);

        $invocations = 0;

        $command = $this->command(function () use (&$invocations): HarnessDrill {
            $invocations++;

            return $this->allGreenDrill();
        });

        self::assertSame(1, $command->run([]), 'a remote SMTP relay is TARGET_NOT_ISOLATED even on the default smoke run');
        self::assertSame(0, $invocations, 'fail-closed: the drill factory is never invoked against a remote mail target');
    }

    public function testTheDefaultSmokeRunWithARemoteClamdHostNeverInvokesTheDrillFactory(): void
    {
        $this->forceEnv([
            'asset.scanner'    => 'clamd',
            'asset.clamd.host' => 'clamd.internal.example',
            'asset.clamd.port' => '3310',
        ]);

        $invocations = 0;

        $command = $this->command(function () use (&$invocations): HarnessDrill {
            $invocations++;

            return $this->allGreenDrill();
        });

        self::assertSame(1, $command->run([]), 'a remote clamd target is TARGET_NOT_ISOLATED even on the default smoke run');
        self::assertSame(0, $invocations, 'fail-closed: the drill factory is never invoked against a remote scanner target');
    }

    // ----------------------------------------------------------------
    // Harness
    // ----------------------------------------------------------------

    private function command(Closure $factory): HarnessDrillCommand
    {
        $command = new HarnessDrillCommand(new NullLogger(), new Commands());
        $command->drillFactory = $factory;

        return $command;
    }

    private function allGreenDrill(): HarnessDrill
    {
        return new HarnessDrill(
            new CommandStorageDouble(),
            $this->eicarAwareScanner(),
            'clamd',
            new CommandMailerDouble(true),
            true,
        );
    }

    /** Scanner double that REJECTS the EICAR probe key and PASSES the clean probe. */
    private function eicarAwareScanner(): AssetScannerInterface
    {
        return new class () implements AssetScannerInterface {
            public function scan(ScanSubject $subject): ScanOutcome
            {
                $infected = str_contains($subject->objectKey, 'eicar');

                return new ScanOutcome(
                    'command-double',
                    $infected ? ScanVerdict::REJECTED : ScanVerdict::PASSED,
                    $infected ? 'Eicar-Test-Signature FOUND' : '',
                );
            }
        };
    }

    /**
     * Force environment facts through $_ENV. The ORIGINAL pre-test values
     * are saved ONLY on the first forcing (setUp): a lane that re-forces
     * a different value mid-test must not overwrite the original
     * snapshot — the tearDown would then restore the setUp values and
     * LEAK them for the rest of the process (the CI-feedback lesson:
     * a leaked $_ENV['asset.storageAdapter'] wins over later
     * putenv/$_SERVER postures and re-binds foreign lanes' adapters).
     *
     * @param array<string, string> $values
     */
    private function forceEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, $this->savedEnv)) {
                $this->savedEnv[$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;
            }

            $_ENV[$key] = $value;
        }
    }

    /**
     * The runbook §2 contract — the documented local harness targets
     * (the ONLY positive target set the HARN-07 isolation gate accepts;
     * deploy/local-harness/docker-compose.yml +
     * docs/runbooks/LOCAL-INTEGRATION-HARNESS.md §1/§2).
     */
    private function forceDocumentedLocalTargets(): void
    {
        $this->forceEnv([
            'asset.storageAdapter' => 's3',
            'asset.scanner'        => 'clamd',
            'email.SMTPHost'       => '127.0.0.1',
            'email.SMTPPort'       => '1025',
            'asset.s3.endpoint'    => '127.0.0.1:9100',
            'asset.s3.bucket'      => 'fontmarket-harness',
            'asset.s3.pathStyle'   => 'true',
            'asset.s3.useHttp'     => 'true',
            'asset.clamd.host'     => '127.0.0.1',
            'asset.clamd.port'     => '3310',
        ]);
    }
}

/**
 * In-memory storing storage double for the command-level lanes; can
 * corrupt the read-back to force the storage drill's FAIL.
 */
final class CommandStorageDouble implements StorageAdapterInterface
{
    /** @var array<string, string> */
    private array $objects = [];

    public function __construct(private readonly bool $corruptRead = false)
    {
    }

    public function bucketName(): string
    {
        return 'command-double';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $this->objects[$objectKey] = $bytes;
    }

    public function get(string $objectKey): ?string
    {
        return $this->corruptRead ? 'corrupted-by-double' : ($this->objects[$objectKey] ?? null);
    }

    public function exists(string $objectKey): bool
    {
        return isset($this->objects[$objectKey]);
    }

    public function delete(string $objectKey): void
    {
        unset($this->objects[$objectKey]);
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
    {
        // Unused by the drill.
    }

    public function localReadablePath(string $objectKey): string
    {
        return '/dev/null';
    }

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        // No-op double (the drill reads through get()).
    }

    public function releaseLocalPath(string $path): void
    {
        // No-op double (nothing materialized).
    }

    public function sizeBytes(string $objectKey): ?int
    {
        return null;
    }

    public function presign(string $objectKey, string $method, int $ttlSeconds): ?string
    {
        return null;
    }
}

final class CommandMailerDouble implements EmailSenderInterface
{
    public function __construct(private readonly bool $accepts)
    {
    }

    public function send(string $to, string $subject, string $htmlBody): bool
    {
        return $this->accepts;
    }
}
