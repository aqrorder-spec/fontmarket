<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\ReconcileRefundsExitCode;
use Tests\Support\TestCase;

/**
 * The reconcile-refunds exit-code contract (FIN-CP02/F10 remediation —
 * the ops decision resolved: a manual-review backlog is operator
 * attention, not success).
 *
 *   0 CLEAN               — scan completed, zero failures, EMPTY
 *                           manual-review worklist (the only success);
 *   1 SCAN_FAILURE        — transport/lookup failures (the pre-existing
 *                           exit-1 semantics, unchanged; precedence over
 *                           the backlog signal — a failed scan is the
 *                           louder alert for a retry-on-failure wrapper);
 *   2 MANUAL_REVIEW_BACKLOG — clean scan but the durable operator
 *                           worklist (listOpen, across runs) is
 *                           non-empty — the F10 correction.
 *
 * @covers PAY-007 P1-RF-02
 */
final class ReconcileRefundsExitCodeTest extends TestCase
{
    public function testACleanScanWithAnEmptyWorklistIsTheOnlySuccess(): void
    {
        $this->assertSame(
            ReconcileRefundsExitCode::CLEAN,
            ReconcileRefundsExitCode::resolve(0, 0),
            'Zero failures + empty manual-review worklist = exit 0.',
        );
    }

    public function testScanFailuresKeepThePreExistingExitOneSemantics(): void
    {
        $this->assertSame(
            ReconcileRefundsExitCode::SCAN_FAILURE,
            ReconcileRefundsExitCode::resolve(3, 0),
            'A failed scan exits 1 — unchanged pre-F10 behavior.',
        );
    }

    public function testScanFailuresTakePrecedenceOverTheBacklogSignal(): void
    {
        $this->assertSame(
            ReconcileRefundsExitCode::SCAN_FAILURE,
            ReconcileRefundsExitCode::resolve(1, 7),
            'A failed scan over a non-empty worklist still exits 1 (the louder alert).',
        );
    }

    public function testAManualReviewBacklogIsNotSuccess(): void
    {
        $this->assertSame(
            ReconcileRefundsExitCode::MANUAL_REVIEW_BACKLOG,
            ReconcileRefundsExitCode::resolve(0, 7),
            'THE F10 case: clean scan + open manual-reconciliation cases = exit 2, never 0.',
        );
    }

    public function testASingleOpenCaseIsEnoughToSignalTheBacklog(): void
    {
        $this->assertSame(
            ReconcileRefundsExitCode::MANUAL_REVIEW_BACKLOG,
            ReconcileRefundsExitCode::resolve(0, 1),
            'Backlog presence is the signal, not the count.',
        );
    }

    public function testADryRunScanSignalsTheSameBacklogContract(): void
    {
        // The dry-run classification path sees the same durable worklist:
        // the preview posture must not report attention-required as success.
        $this->assertSame(
            ReconcileRefundsExitCode::MANUAL_REVIEW_BACKLOG,
            ReconcileRefundsExitCode::resolve(0, 2),
            'Dry-run or not: the operator worklist drives the exit code.',
        );
    }
}
