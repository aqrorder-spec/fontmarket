<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

/**
 * The reconcile-refunds exit-code contract (FIN-CP02/F10 remediation —
 * the ops decision resolved agent-side under the owner's disposition
 * authorization): a manual-review backlog is operator attention, NOT
 * success.
 *
 *   0 (CLEAN)                  — scan completed, zero failures, EMPTY
 *                                manual-review worklist. The only exit a
 *                                scheduler may treat as "nothing to do".
 *   1 (SCAN_FAILURE)           — transport/lookup failures during the
 *                                scan (the pre-F10 semantics, unchanged).
 *                                Takes precedence over the backlog
 *                                signal: a failed scan is the louder
 *                                alert — retry-on-failure wrappers keep
 *                                retrying instead of switching to an
 *                                attention alert.
 *   2 (MANUAL_REVIEW_BACKLOG)  — the scan itself is clean, but the
 *                                durable operator worklist
 *                                (refund_recovery_cases, listOpen,
 *                                across runs — not this scan's holds
 *                                alone) is non-empty: exit-code-based
 *                                scheduling must be able to see the
 *                                operator attention required.
 *
 * @covers PAY-007 P1-RF-02
 */
final class ReconcileRefundsExitCode
{
    public const CLEAN = 0;

    public const SCAN_FAILURE = 1;

    public const MANUAL_REVIEW_BACKLOG = 2;

    /**
     * Resolve the exit code for a completed reconciliation scan.
     *
     * @param int $failed          transport/lookup failures surfaced per row
     *                             by this scan (the reservation stays open;
     *                             the scan moves on).
     * @param int $openManualCases the count of OPEN manual-reconciliation
     *                             cases in the durable operator worklist.
     */
    public static function resolve(int $failed, int $openManualCases): int
    {
        if ($failed > 0) {
            return self::SCAN_FAILURE;
        }

        return $openManualCases > 0 ? self::MANUAL_REVIEW_BACKLOG : self::CLEAN;
    }
}
