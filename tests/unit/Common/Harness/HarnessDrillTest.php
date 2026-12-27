<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Harness;

use Common\Harness\HarnessDrill;
use Common\Contracts\EmailSenderInterface;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Enums\ScanVerdict;
use Modules\Asset\Domain\ValueObjects\ScanOutcome;
use Modules\Asset\Domain\ValueObjects\ScanSubject;
use Modules\Asset\Infrastructure\Adapters\Scanning\ScannerUnavailable;
use RuntimeException;
use Tests\Support\Delivery\FakeStorageAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Tests\Support\TestCase;

/**
 * The local-integration harness drill runner (wave 4 Batch C —
 * MinIO/ClamAV/Mailpit drills per docs/runbooks/
 * LOCAL-INTEGRATION-HARNESS.md): each drill runs through the app's OWN
 * adapter seams (storage round-trip, clamd EICAR+clean verdicts, SMTP
 * probe send) and reports PASS/FAIL/SKIP with fail-closed semantics —
 * a FAIL exits 1; a SKIP (nothing configured to drill) never masquerades
 * as success.
 *
 * @covers wave 4 harness drills (operational tooling; no business policy)
 */
final class HarnessDrillTest extends TestCase
{
    public function testTheStorageDrillPassesOnARoundTrip(): void
    {
        $report = $this->runner()->drill();

        self::assertSame('PASS', $report['storage']['status']);
        self::assertStringContainsString('round-trip', $report['storage']['detail']);
    }

    public function testTheStorageDrillFailsClosedOnReadbackMismatch(): void
    {
        $report = $this->runner(storage: new CorruptingStorageAdapter())->drill();

        self::assertSame('FAIL', $report['storage']['status']);
        self::assertStringContainsString('mismatch', $report['storage']['detail']);
    }

    /**
     * HARN-01: the probe key MUST satisfy the adapters' public key
     * contract (^[a-z0-9-]+/[0-9A-Za-z]{22}\.[a-z0-9]{1,8}$ — both
     * built-in adapters validate it BEFORE any storage I/O). Red at
     * baseline: the hyphenated `drill-<16 hex>` filename segment fails
     * the [0-9A-Za-z]{22} part of the contract.
     */
    public function testTheStorageDrillKeySatisfiesTheAdaptersPublicKeyContract(): void
    {
        $storage = new ScriptedStorageAdapter();

        $report = $this->runner(storage: $storage)->drill();

        self::assertSame('PASS', $report['storage']['status']);
        self::assertNotNull($storage->lastPutKey);
        self::assertSame(
            1,
            preg_match('#^[a-z0-9-]+/[0-9A-Za-z]{22}\.[a-z0-9]{1,8}$#', $storage->lastPutKey),
            sprintf('the minted probe key "%s" must match the adapters\' documented key contract', $storage->lastPutKey),
        );
    }

    /**
     * HARN-01 regression through the REAL adapter: the drill must reach
     * the LocalFilesystemAdapter's actual put/get/delete I/O (a malformed
     * key would be refused before any I/O — the baseline failure).
     */
    public function testTheStorageDrillPassesThroughTheRealLocalAdapter(): void
    {
        $base    = sys_get_temp_dir() . '/fm-harness-drill-' . bin2hex(random_bytes(4));
        $storage = new LocalFilesystemAdapter($base);

        try {
            $report = $this->runner(storage: $storage)->drill();

            self::assertSame('PASS', $report['storage']['status']);
            self::assertStringContainsString('round-trip', $report['storage']['detail']);
            self::assertStringContainsString('delete-verified', $report['storage']['detail']);
        } finally {
            $this->removeTree($base);
        }
    }

    /** HARN-02: PASS requires the VERIFIED absence of the probe object. */
    public function testTheStorageDrillVerifiesTheDeletionBeforeReportingPass(): void
    {
        $storage = new ScriptedStorageAdapter();

        $report = $this->runner(storage: $storage)->drill();

        self::assertSame('PASS', $report['storage']['status']);
        self::assertFalse($storage->exists((string) $storage->lastPutKey), 'the probe object must be absent after the drill');
    }

    /** HARN-02: a delete exception can never surface as PASS. */
    public function testTheStorageDrillFailsWhenTheDeleteThrows(): void
    {
        $report = $this->runner(storage: new ScriptedStorageAdapter(failDelete: true))->drill();

        self::assertSame('FAIL', $report['storage']['status']);
        self::assertStringContainsString('cleanup NOT verified', $report['storage']['detail']);
        self::assertStringContainsString('delete refused by double', $report['storage']['detail']);
    }

    /** HARN-02: an object that survives delete() can never surface as PASS. */
    public function testTheStorageDrillFailsWhenTheProbeSurvivesTheDelete(): void
    {
        $report = $this->runner(storage: new ScriptedStorageAdapter(ignoreDelete: true))->drill();

        self::assertSame('FAIL', $report['storage']['status']);
        self::assertStringContainsString('cleanup NOT verified', $report['storage']['detail']);
        self::assertStringContainsString('still present after delete', $report['storage']['detail']);
    }

    /**
     * HARN-02: a GET failure after a successful PUT is the primary FAIL,
     * and the probe is STILL cleaned up (never orphaned by the outer
     * catch — the baseline behavior).
     */
    public function testTheStorageDrillCleansUpWhenTheReadBackThrowsAfterPut(): void
    {
        $storage = new ScriptedStorageAdapter(failGet: true);

        $report = $this->runner(storage: $storage)->drill();

        self::assertSame('FAIL', $report['storage']['status']);
        self::assertStringContainsString('read-back failed', $report['storage']['detail']);
        self::assertStringContainsString('get refused by double', $report['storage']['detail']);
        self::assertSame(1, $storage->deleteAttempts, 'cleanup must be attempted despite the primary read-back failure');
        self::assertFalse($storage->exists((string) $storage->lastPutKey), 'the orphaned probe must be cleaned up');
    }

    /**
     * HARN-02: a PUT failure still attempts cleanup — the failed put may
     * have been a PARTIAL write that landed the probe object.
     */
    public function testTheStorageDrillCleansUpAfterAPartialPutFailure(): void
    {
        $storage = new ScriptedStorageAdapter(failPut: true);

        $report = $this->runner(storage: $storage)->drill();

        self::assertSame('FAIL', $report['storage']['status']);
        self::assertStringContainsString('refused the drill', $report['storage']['detail']);
        self::assertStringContainsString('put refused by double', $report['storage']['detail']);
        self::assertSame(1, $storage->deleteAttempts, 'cleanup must be attempted after a possibly-partial put failure');
    }

    public function testTheScannerDrillProvesTheEicarAndCleanVerdictsUnderClamd(): void
    {
        $report = $this->runner(scanner: new ScriptedScanner(ScanVerdict::PASSED), scannerSelection: 'clamd')->drill();

        self::assertSame('PASS', $report['scanner']['status']);
        self::assertStringContainsString('EICAR', $report['scanner']['detail']);
        self::assertStringContainsString('clean', $report['scanner']['detail']);
    }

    public function testTheScannerDrillFailsWhenTheCleanProbeIsRejected(): void
    {
        $report = $this->runner(scanner: new ScriptedScanner(ScanVerdict::REJECTED), scannerSelection: 'clamd')->drill();

        self::assertSame('FAIL', $report['scanner']['status']);
    }

    public function testTheScannerDrillFailsClosedWhenClamdIsUnreachable(): void
    {
        $report = $this->runner(scanner: new UnavailableScanner(), scannerSelection: 'clamd')->drill();

        self::assertSame('FAIL', $report['scanner']['status']);
        self::assertStringContainsString('unreachable', $report['scanner']['detail']);
    }

    public function testTheScannerDrillSkipsUnderANonClamdPosture(): void
    {
        $report = $this->runner()->drill();

        self::assertSame('SKIP', $report['scanner']['status']);
        self::assertStringContainsString('noop', $report['scanner']['detail']);
    }

    public function testTheMailDrillPassesOnAnAcceptedProbe(): void
    {
        $report = $this->runner(mailer: new SpyMailer(true), smtpConfigured: true)->drill();

        self::assertSame('PASS', $report['mail']['status']);
    }

    public function testTheMailDrillFailsOnARejectedProbe(): void
    {
        $report = $this->runner(mailer: new SpyMailer(false), smtpConfigured: true)->drill();

        self::assertSame('FAIL', $report['mail']['status']);
    }

    public function testTheMailDrillSkipsWithoutSmtp(): void
    {
        $report = $this->runner(mailer: new SpyMailer(true), smtpConfigured: false)->drill();

        self::assertSame('SKIP', $report['mail']['status']);
        self::assertStringContainsString('SMTP', $report['mail']['detail']);
    }

    /**
     * @param array<string, mixed>|null $overrides
     */
    private function runner(
        ?\Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface $storage = null,
        ?AssetScannerInterface $scanner = null,
        string $scannerSelection = 'noop',
        ?EmailSenderInterface $mailer = null,
        bool $smtpConfigured = false,
    ): HarnessDrill {
        return new HarnessDrill(
            $storage ?? new InMemoryStorageDouble(),
            $scanner ?? new ScriptedScanner(ScanVerdict::PASSED),
            $scannerSelection,
            $mailer ?? new SpyMailer(true),
            $smtpConfigured,
        );
    }

    /** Recursive fs cleanup for the real-adapter lane. */
    private function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (glob($dir . '/*') ?: [] as $entry) {
            if (is_dir($entry)) {
                $this->removeTree($entry);
            } else {
                @unlink($entry);
            }
        }

        @rmdir($dir);
    }
}

/**
 * Verdict-scripted scanner double (the real drill target is ClamdAssetScanner
 * — its own protocol-level lanes prove the wire; here the verdicts are the
 * drill inputs).
 */
final class ScriptedScanner implements AssetScannerInterface
{
    public function __construct(private readonly ScanVerdict $verdict)
    {
    }

    public function scan(ScanSubject $subject): ScanOutcome
    {
        // The drill's EICAR probe is identified by its object key: the
        // double answers the INFECTED verdict for it, the constructor
        // verdict for everything else (the "clean probe rejected" lane
        // constructs the double with REJECTED).
        $infected = str_contains($subject->objectKey, 'eicar');
        $verdict  = $infected ? ScanVerdict::REJECTED : $this->verdict;

        return new ScanOutcome(
            'scripted-drill',
            $verdict,
            $verdict === ScanVerdict::REJECTED ? 'Eicar-Test-Signature FOUND' : '',
        );
    }
}

final class UnavailableScanner implements AssetScannerInterface
{
    public function scan(ScanSubject $subject): ScanOutcome
    {
        throw ScannerUnavailable::unreachable('clamd unreachable (drill double)');
    }
}

final class SpyMailer implements EmailSenderInterface
{
    public bool $sent = false;

    public function __construct(private readonly bool $accepts)
    {
    }

    public function send(string $to, string $subject, string $htmlBody): bool
    {
        $this->sent = true;

        return $this->accepts;
    }
}

/** In-memory STORING double (put actually stores — the Delivery fake is read-only). */
final class InMemoryStorageDouble implements \Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface
{
    /** @var array<string, string> */
    private array $objects = [];

    public function bucketName(): string
    {
        return 'in-memory-double';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $this->objects[$objectKey] = $bytes;
    }

    public function get(string $objectKey): ?string
    {
        return $this->objects[$objectKey] ?? null;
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
        $this->objects[$targetKey] = $this->objects[$sourceKey] ?? '';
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

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        // No-op double (the drill reads through get()).
    }
}

/**
 * Storage double that CORRUPTS the read-back (mismatch drill input).
 * Standalone (the final-fake lesson, session 20): implements the seam
 * directly instead of extending the final FakeStorageAdapter.
 */
final class CorruptingStorageAdapter implements \Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface
{
    /** @var array<string, string> */
    private array $objects = [];

    public function bucketName(): string
    {
        return 'corrupting-double';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $this->objects[$objectKey] = $bytes;
    }

    public function get(string $objectKey): ?string
    {
        return 'corrupted-by-double';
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

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        // No-op double (the drill reads through get()).
    }
}

/**
 * Scriptable storage double for the HARN-01/HARN-02 lanes: records the
 * minted probe key and the cleanup attempts, and can fail put/get/delete
 * or let the object SURVIVE the delete (the false-green input).
 */
final class ScriptedStorageAdapter implements \Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface
{
    public ?string $lastPutKey = null;

    public int $deleteAttempts = 0;

    /** @var array<string, string> */
    private array $objects = [];

    public function __construct(
        private readonly bool $failPut = false,
        private readonly bool $failGet = false,
        private readonly bool $failDelete = false,
        private readonly bool $ignoreDelete = false,
    ) {
    }

    public function bucketName(): string
    {
        return 'scripted-double';
    }

    public function put(string $objectKey, string $bytes, string $contentType): void
    {
        $this->lastPutKey = $objectKey;

        if ($this->failPut) {
            throw new RuntimeException('put refused by double');
        }

        $this->objects[$objectKey] = $bytes;
    }

    public function get(string $objectKey): ?string
    {
        if ($this->failGet) {
            throw new RuntimeException('get refused by double');
        }

        return $this->objects[$objectKey] ?? null;
    }

    public function exists(string $objectKey): bool
    {
        return isset($this->objects[$objectKey]);
    }

    public function delete(string $objectKey): void
    {
        $this->deleteAttempts++;

        if ($this->failDelete) {
            throw new RuntimeException('delete refused by double');
        }

        if (! $this->ignoreDelete) {
            unset($this->objects[$objectKey]);
        }
    }

    public function copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null): void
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

    public function readToStream(string $objectKey, $destination, ?int $maxBytes = null): void
    {
        // No-op double (the drill reads through get()).
    }
}
