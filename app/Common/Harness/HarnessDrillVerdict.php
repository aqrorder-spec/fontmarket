<?php

declare(strict_types=1);

namespace Common\Harness;

/**
 * The harness:drill posture gate + verdict mapper (HARNESS-03 + HARN-06
 * remediation): the CLI wrapper's decisions live HERE — pure and
 * unit-tested — so the command stays a thin shell (the repo's
 * ReconcileRefundsExitCode convention: the contract in the tested layer,
 * one-line delegation from the Presentation wrapper).
 *
 * Two decisions, both fail-closed and posture-honest:
 *
 * 1. postureGate() — the fail-fast integration-profile gate:
 *    `spark harness:drill minio` REQUIRES the full MinIO/ClamAV/Mailpit
 *    posture (asset.storageAdapter=s3 + asset.scanner=clamd + a
 *    non-empty email.SMTPHost) BEFORE any drill executes. A missing
 *    posture is NOT_CONFIGURED (exit 1) and the drills never run — a
 *    default local configuration can never claim the profile. Unknown
 *    profile names fail closed the same way. null = no profile
 *    requested (the default smoke run) or the posture satisfies it.
 *
 * 2. resolve() — the honest verdict over a COMPLETED run:
 *    FAILED  (exit 1) — any drill FAILED (fail-closed, unchanged);
 *    PARTIAL (exit 0) — no FAIL but some SKIP: nothing configured to
 *            drill; honest, never a failure, and the summary SAYS
 *            PARTIAL — a SKIP never masquerades as the full posture;
 *    PASSED  (exit 0) — all drills green: the only full-posture claim.
 *
 * A third, sibling decision lives in HarnessTargetIsolation (HARN-07,
 * the local-TARGET isolation gate): it reuses this verdict VO and
 * constructs its denials through denial() — TARGET_NOT_ISOLATED, exit
 * 1, drills never executed — so the CLI wrapper delegates every
 * decision to the same tested contract shape.
 *
 * The exit-code contract (0 green/partial, 1 failure/not-configured) is
 * the operator-facing surface: exit-code-based scheduling reads it.
 *
 * No business policy is decided here (AGENT-RULES TBD protection) —
 * these are operational-readiness verdicts only.
 */
final class HarnessDrillVerdict
{
    public const EXIT_GREEN = 0;

    public const EXIT_FAILURE = 1;

    public const PROFILE_MINIO = 'minio';

    public const PASSED = 'PASSED';

    public const PARTIAL = 'PARTIAL';

    public const FAILED = 'FAILED';

    public const NOT_CONFIGURED = 'NOT_CONFIGURED';

    /** HARN-07: the local-target isolation denial (drills never executed). */
    public const TARGET_NOT_ISOLATED = 'TARGET_NOT_ISOLATED';

    private function __construct(
        public readonly string $verdict,
        public readonly int $exitCode,
        public readonly string $summary,
    ) {
    }

    /**
     * The fail-fast profile gate: runs BEFORE any drill so a
     * not-configured profile never executes (or claims) the drills.
     *
     * @param string $storageSelection AdapterSelection::storageSelection() ('local'|'s3')
     * @param string $scannerSelection AdapterSelection::scannerSelection() ('noop'|'clamd')
     */
    public static function postureGate(
        string $profile,
        string $storageSelection,
        string $scannerSelection,
        bool $smtpConfigured,
    ): ?self {
        if ($profile === '') {
            return null; // no profile requested — the default smoke run
        }

        if ($profile !== self::PROFILE_MINIO) {
            return new self(
                self::NOT_CONFIGURED,
                self::EXIT_FAILURE,
                sprintf(
                    'harness:drill profile "%s" is unknown — the only supported integration profile is "%s" (fail-closed).',
                    $profile,
                    self::PROFILE_MINIO,
                ),
            );
        }

        $missing = [];

        if ($storageSelection !== 's3') {
            $missing[] = 'asset.storageAdapter=s3 (the SigV4 adapter against MinIO)';
        }

        if ($scannerSelection !== 'clamd') {
            $missing[] = 'asset.scanner=clamd';
        }

        if (! $smtpConfigured) {
            $missing[] = 'email.SMTPHost (the Mailpit relay)';
        }

        if ($missing !== []) {
            return new self(
                self::NOT_CONFIGURED,
                self::EXIT_FAILURE,
                sprintf(
                    'harness:drill profile "minio" NOT configured: missing %s — the run never claims the MinIO/ClamAV/Mailpit posture (fail-fast, no drills executed).',
                    implode('; ', $missing),
                ),
            );
        }

        return null; // profile requested and the posture satisfies it — run the drills
    }

    /**
     * A fail-closed denial verdict (exit 1) for the sibling gates that
     * reuse this VO (HARN-07's HarnessTargetIsolation) — the constructor
     * stays private; every verdict in the system is born from a named,
     * documented decision.
     */
    public static function denial(string $verdict, string $summary): self
    {
        return new self($verdict, self::EXIT_FAILURE, $summary);
    }

    /**
     * The honest verdict over a completed drill report.
     *
     * @param array<string, array{status: string, detail: string}> $report
     */
    public static function resolve(array $report): self
    {
        $failures = 0;
        $skips    = 0;

        foreach ($report as $outcome) {
            if ($outcome['status'] === 'FAIL') {
                $failures++;
            } elseif ($outcome['status'] === 'SKIP') {
                $skips++;
            }
        }

        if ($failures > 0) {
            return new self(
                self::FAILED,
                self::EXIT_FAILURE,
                sprintf(
                    'harness:drill FAILED — %d drill(s) failed. The configured integration posture is NOT ready (see the FAIL lines above).',
                    $failures,
                ),
            );
        }

        if ($skips > 0) {
            return new self(
                self::PARTIAL,
                self::EXIT_GREEN,
                sprintf(
                    'harness:drill PARTIAL — %d drill(s) skipped (nothing configured to drill); only the drills the environment actually configured were exercised. This is NOT the full MinIO/ClamAV/Mailpit posture — run "spark harness:drill minio" to gate on it.',
                    $skips,
                ),
            );
        }

        return new self(
            self::PASSED,
            self::EXIT_GREEN,
            'harness:drill PASSED — the full posture is green: storage, scanner, and mail.',
        );
    }
}
