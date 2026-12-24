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
use Tests\Support\Delivery\FakeStorageAdapter;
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

    public function copy(string $sourceKey, string $targetKey): void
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
