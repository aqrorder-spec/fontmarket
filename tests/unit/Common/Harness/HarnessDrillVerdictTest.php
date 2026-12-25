<?php

declare(strict_types=1);

namespace Tests\Unit\Common\Harness;

use Common\Harness\HarnessDrillVerdict;
use Tests\Support\TestCase;

/**
 * The harness:drill verdict mapper lanes (HARNESS-03 + HARN-06
 * remediation): the pure decisions the CLI wrapper delegates to —
 * postureGate (the fail-fast minio profile gate: a default local
 * posture can never claim the MinIO/ClamAV/Mailpit profile) and
 * resolve (the posture-honest verdict over a completed report: a SKIP
 * mix is PARTIAL and NEVER surfaced as the full posture; a FAIL is
 * exit 1, fail-closed, unchanged).
 *
 * @covers HARNESS-03 HARNESS-06 (docs/audit/HARNESS/HARNESS-AUDIT.md §3)
 */
final class HarnessDrillVerdictTest extends TestCase
{
    // ----------------------------------------------------------------
    // postureGate — the fail-fast integration-profile gate
    // ----------------------------------------------------------------

    public function testNoProfileRequestedSkipsTheGate(): void
    {
        self::assertNull(HarnessDrillVerdict::postureGate('', 'local', 'noop', false));
        self::assertNull(HarnessDrillVerdict::postureGate('', 's3', 'clamd', true));
    }

    public function testTheFullS3ClamdSmtpPosturePassesTheMinioGate(): void
    {
        self::assertNull(HarnessDrillVerdict::postureGate('minio', 's3', 'clamd', true));
    }

    /** The HARN-03 red case: a local storage posture must fail fast, never claim the minio profile. */
    public function testTheMinioGateFailsFastWhenTheStorageAdapterIsNotS3(): void
    {
        $gate = HarnessDrillVerdict::postureGate('minio', 'local', 'clamd', true);

        self::assertNotNull($gate);
        self::assertSame('NOT_CONFIGURED', $gate->verdict);
        self::assertSame(1, $gate->exitCode);
        self::assertStringContainsString('asset.storageAdapter=s3', $gate->summary);
        self::assertStringContainsString('fail-fast', $gate->summary);
    }

    public function testTheMinioGateFailsFastWhenTheScannerIsNotClamd(): void
    {
        $gate = HarnessDrillVerdict::postureGate('minio', 's3', 'noop', true);

        self::assertNotNull($gate);
        self::assertSame('NOT_CONFIGURED', $gate->verdict);
        self::assertSame(1, $gate->exitCode);
        self::assertStringContainsString('asset.scanner=clamd', $gate->summary);
    }

    public function testTheMinioGateFailsFastWithoutSmtp(): void
    {
        $gate = HarnessDrillVerdict::postureGate('minio', 's3', 'clamd', false);

        self::assertNotNull($gate);
        self::assertSame('NOT_CONFIGURED', $gate->verdict);
        self::assertSame(1, $gate->exitCode);
        self::assertStringContainsString('email.SMTPHost', $gate->summary);
    }

    /** The default-config posture names every missing piece at once. */
    public function testTheDefaultLocalPostureNamesAllThreeMissingPieces(): void
    {
        $gate = HarnessDrillVerdict::postureGate('minio', 'local', 'noop', false);

        self::assertNotNull($gate);
        self::assertStringContainsString('asset.storageAdapter=s3', $gate->summary);
        self::assertStringContainsString('asset.scanner=clamd', $gate->summary);
        self::assertStringContainsString('email.SMTPHost', $gate->summary);
    }

    public function testAnUnknownProfileFailsClosed(): void
    {
        $gate = HarnessDrillVerdict::postureGate('banana', 's3', 'clamd', true);

        self::assertNotNull($gate);
        self::assertSame('NOT_CONFIGURED', $gate->verdict);
        self::assertSame(1, $gate->exitCode);
        self::assertStringContainsString('unknown', $gate->summary);
    }

    // ----------------------------------------------------------------
    // resolve — the posture-honest verdict over a completed report
    // ----------------------------------------------------------------

    public function testAnAllGreenReportIsTheOnlyPassed(): void
    {
        $verdict = HarnessDrillVerdict::resolve([
            'storage' => ['status' => 'PASS', 'detail' => 'round-trip'],
            'scanner' => ['status' => 'PASS', 'detail' => 'verdicts'],
            'mail'    => ['status' => 'PASS', 'detail' => 'accepted'],
        ]);

        self::assertSame('PASSED', $verdict->verdict);
        self::assertSame(0, $verdict->exitCode);
        self::assertStringContainsString('full posture is green', $verdict->summary);
    }

    /** The HARN-03 red case: skips can never claim the full posture. */
    public function testASkipMixIsPartialNeverTheFullPostureClaim(): void
    {
        $verdict = HarnessDrillVerdict::resolve([
            'storage' => ['status' => 'PASS', 'detail' => 'round-trip'],
            'scanner' => ['status' => 'SKIP', 'detail' => 'noop posture'],
            'mail'    => ['status' => 'SKIP', 'detail' => 'no SMTP'],
        ]);

        self::assertSame('PARTIAL', $verdict->verdict);
        self::assertSame(0, $verdict->exitCode);
        self::assertStringContainsString('PARTIAL', $verdict->summary);
        self::assertStringContainsString('NOT the full MinIO/ClamAV/Mailpit posture', $verdict->summary);
        self::assertStringNotContainsString('PASSED', $verdict->summary);
    }

    public function testAFailureDominatesTheSkips(): void
    {
        $verdict = HarnessDrillVerdict::resolve([
            'storage' => ['status' => 'FAIL', 'detail' => 'refused'],
            'scanner' => ['status' => 'SKIP', 'detail' => 'noop posture'],
            'mail'    => ['status' => 'SKIP', 'detail' => 'no SMTP'],
        ]);

        self::assertSame('FAILED', $verdict->verdict);
        self::assertSame(1, $verdict->exitCode);
    }

    public function testMultipleFailuresAreCountedInTheSummary(): void
    {
        $verdict = HarnessDrillVerdict::resolve([
            'storage' => ['status' => 'FAIL', 'detail' => 'refused'],
            'scanner' => ['status' => 'FAIL', 'detail' => 'unreachable'],
            'mail'    => ['status' => 'SKIP', 'detail' => 'no SMTP'],
        ]);

        self::assertSame('FAILED', $verdict->verdict);
        self::assertSame(1, $verdict->exitCode);
        self::assertStringContainsString('2 drill(s) failed', $verdict->summary);
    }
}
