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
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Psr\Log\NullLogger;
use Tests\Support\TestCase;

/**
 * COMMAND-LEVEL lanes for `harness:drill` (HARN-06 remediation — the
 * audit's gap: the CLI wrapper's exit wiring was source-reviewed only).
 * The command gains a public drillFactory seam (null in production =
 * the real configured adapter services); here known drills are injected
 * and the EXACT exit codes are asserted: PASS → 0, any FAIL → 1,
 * SKIP-mix → 0 (PARTIAL honesty), and the minio profile fails fast
 * (exit 1, the drill factory NEVER invoked) under a default posture.
 *
 * The posture facts the gate reads (asset.storageAdapter /
 * asset.scanner / email.SMTPHost) are FORCED through $_ENV with
 * save/restore so the lanes are deterministic regardless of the
 * runner's environment.
 *
 * @covers HARNESS-06 (docs/audit/HARNESS/HARNESS-AUDIT.md §3)
 */
final class HarnessDrillCommandTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The default posture for every lane in this class.
        $this->forcePosture(storage: 'local', scanner: 'noop', smtp: '');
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

    public function testTheMinioProfileRunsTheDrillsWhenThePostureIsConfigured(): void
    {
        $this->forcePosture(storage: 's3', scanner: 'clamd', smtp: '127.0.0.1');

        $invocations = 0;

        $command = $this->command(function () use (&$invocations): HarnessDrill {
            $invocations++;

            return $this->allGreenDrill();
        });

        self::assertSame(0, $command->run(['minio']), 'the configured minio profile runs the drills and exits 0 when green');
        self::assertSame(1, $invocations, 'the drill factory was invoked once');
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
     * Force the posture facts through $_ENV. The ORIGINAL pre-test values
     * are saved ONLY on the first forcing (setUp): a lane that re-forces
     * a different posture mid-test must not overwrite the original
     * snapshot — the tearDown would then restore the setUp values and
     * LEAK them for the rest of the process (the CI-feedback lesson:
     * a leaked $_ENV['asset.storageAdapter'] wins over later
     * putenv/$_SERVER postures and re-binds foreign lanes' adapters).
     *
     * @param array<string, string> $values
     */
    private function forcePosture(string $storage, string $scanner, string $smtp): void
    {
        foreach (
            [
                'asset.storageAdapter' => $storage,
                'asset.scanner'         => $scanner,
                'email.SMTPHost'        => $smtp,
            ] as $key => $value
        ) {
            if (! array_key_exists($key, $this->savedEnv)) {
                $this->savedEnv[$key] = array_key_exists($key, $_ENV) ? $_ENV[$key] : null;
            }

            $_ENV[$key] = $value;
        }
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

    public function copy(string $sourceKey, string $targetKey): void
    {
        // Unused by the drill.
    }

    public function localReadablePath(string $objectKey): string
    {
        return '/dev/null';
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
