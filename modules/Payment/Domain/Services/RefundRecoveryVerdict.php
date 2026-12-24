<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Services;

use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch;

/**
 * The ONE shared refund/recovery-case verdict-consistency rule
 * (P1-FIN-RR-06, financial re-audit follow-up).
 *
 * The refund row and its recovery case represent the SAME refund
 * operation, so their terminal verdicts must never disagree:
 *
 *   refund `processed`  requires case resolution `processed`
 *   refund `rejected`   requires case resolution `rejected`
 *
 * A resolved recovery case whose persisted resolution CONTRADICTS the
 * refund's committed terminal status is an integrity conflict — it is
 * never healed, never overwritten, and never answered as an idempotent
 * success. The typed refusal surfaces the inconsistent state for
 * reconciliation while every committed stamp (actor, evidence,
 * resolution, timestamp) stands untouched.
 *
 * Non-terminal refund states (`requested`, `approved`) carry NO
 * terminal verdict and are judged separately — this rule never invents
 * a mapping for them.
 *
 * @covers PAY-007 P1-FIN-RR-06
 */
final class RefundRecoveryVerdict
{
    /**
     * The recovery-case resolution a terminal refund status requires:
     * processed -> processed, rejected -> rejected; null when the
     * status is non-terminal (no verdict exists to compare).
     */
    public static function resolutionForStatus(string $status): ?string
    {
        return match ($status) {
            RefundStatus::PROCESSED->value => RefundRecoveryCase::RESOLUTION_PROCESSED,
            RefundStatus::REJECTED->value => RefundRecoveryCase::RESOLUTION_REJECTED,
            default => null,
        };
    }

    /**
     * Assert that a RESOLVED case's persisted verdict agrees with the
     * refund's committed terminal status (when the refund is terminal
     * and a resolved case exists). Any disagreement is the typed
     * integrity conflict — the caller's boundary rolls back and the
     * committed stamps are never touched.
     *
     * An open (or missing) case is never a disagreement here: healing
     * an open case under the existing legacy-heal policy is legal, and
     * a missing case is surfaced by the callers' own rules.
     */
    public static function assertCaseAgreesWithTerminalRefund(Refund $refund, ?RefundRecoveryCase $case): void
    {
        $expected = self::resolutionForStatus($refund->statusValue());

        if ($expected === null || $case === null || $case->isOpen()) {
            return;
        }

        if ($case->resolution !== $expected) {
            throw RefundCorrelationMismatch::forReason('recovery-case-verdict-conflict', $refund->refundRef);
        }
    }
}
