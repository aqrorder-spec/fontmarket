<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Services;

/**
 * P1-RF-01 (financial P1 follow-up; docs/plans/
 * 2026-12-24-financial-p1-refund-allocation.md): the CUMULATIVE refund
 * allocation math — pure, deterministic, integer-only.
 *
 * Replaces the per-event independent flooring that preceded it: each refund
 * event now advances a CUMULATIVE buyer-refund total R_c, and the booked
 * movement is only the DELTA between the new cumulative allocation and the
 * previously applied cumulative allocation — so any partition of the same
 * total refund (many small events, one aggregated event, any delivery
 * order) converges to identical final ledger totals.
 *
 * Scope (ADR-0019 platform-funded, DEC-010 fee=0/tax=0 posture):
 *
 *   subsidy_target(R_c)  = D                        when R_c == T (full refund)
 *                         = floor(R_c * D / T)      otherwise
 *   creator_target(R_c)  = R_c + subsidy_target(R_c)   [couponed]
 *                         = R_c                       [non-couponed: D = 0]
 *
 * The invariant: cumulative_buyer_refund == cumulative_creator_reversal
 * - cumulative_promotion_expense_reversal, exact at every cumulative point
 * (not just the full-refund boundary the per-event flooring could only
 * approximate).
 *
 * Allocation rule (deterministic, database row order NEVER consulted):
 * creators are ordered ASCENDING creator_id; every NON-final creator gets
 * floor(target * P_i / P_total); the FINAL creator (highest creator_id)
 * receives target - sum(floors) — the allocated sum is ALWAYS exactly the
 * target.
 *
 * @covers FIN-002 P1-RF-01
 */
final class RefundAllocationMath
{
    /**
     * Cumulative promotion-subsidy reversal target for the cumulative buyer
     * refund R_c of a couponed order (captured total T, discount D).
     *
     * Full-refund boundary: R_c == T reverses the ENTIRE discount D exactly
     * (the per-event flooring the P1 audit found could only reach D through
     * one aggregated event, never through a sum of partials).
     */
    public static function subsidyTarget(int $cumulativeBuyerRefund, int $discountMinor, int $capturedTotal): int
    {
        if ($discountMinor <= 0 || $capturedTotal <= 0) {
            return 0;
        }

        if ($cumulativeBuyerRefund >= $capturedTotal) {
            return $discountMinor;
        }

        return intdiv($cumulativeBuyerRefund * $discountMinor, $capturedTotal);
    }

    /**
     * Cumulative creator-payable reversal target for R_c (fee=0/tax=0,
     * platform-funded — the invariant: creator reversal - subsidy
     * reversal == buyer refund at EVERY cumulative point).
     */
    public static function creatorReversalTarget(int $cumulativeBuyerRefund, int $discountMinor, int $capturedTotal): int
    {
        return $cumulativeBuyerRefund + self::subsidyTarget($cumulativeBuyerRefund, $discountMinor, $capturedTotal);
    }

    /**
     * D17-BUILD-01 (TAX-001): the cumulative tax-liability reversal target
     * for the cumulative buyer refund R_c of a NON-COUPONED taxed order
     * (captured total T, locked order tax X) — the subsidyTarget twin:
     *
     *   tax_target(R_c) = X                    when R_c == T (full refund)
     *                     = floor(R_c * X / T)  otherwise
     *
     * The couponed+tax scope stays HELD upstream (DEC-010's recorded
     * gate — never weakened here); the applied cumulative rides the
     * ledger itself (Σ the order's tax_liability debits — the caller's
     * read), so the delta HEALS any per-partial undershoot at the
     * full-refund boundary exactly like the subsidy cumulative does.
     */
    public static function taxTarget(int $cumulativeBuyerRefund, int $taxMinor, int $capturedTotal): int
    {
        if ($taxMinor <= 0 || $capturedTotal <= 0) {
            return 0;
        }

        if ($cumulativeBuyerRefund >= $capturedTotal) {
            return $taxMinor;
        }

        return intdiv($cumulativeBuyerRefund * $taxMinor, $capturedTotal);
    }

    /**
     * Deterministic cumulative allocation of `target` over the per-creator
     * basis: ascending creator_id, floor for every non-final creator, the
     * exact remainder to the final (highest) creator. The output always sums
     * to `target` exactly and is independent of the input array's order.
     *
     * @param array<int, int> $basis creatorId => basis minor (payable for
     *                               couponed orders, gross otherwise)
     *
     * @return array<int, int> creatorId => allocated cumulative minor
     */
    public static function allocate(int $target, array $basis): array
    {
        if ($target <= 0 || $basis === []) {
            return array_fill_keys(array_keys($basis), 0);
        }

        $total = array_sum($basis);

        if ($total <= 0) {
            return array_fill_keys(array_keys($basis), 0);
        }

        ksort($basis, SORT_NUMERIC);

        $creatorIds   = array_keys($basis);
        $finalCreator = $creatorIds[count($creatorIds) - 1];
        $allocated    = [];
        $floored      = 0;

        foreach ($basis as $creatorId => $basisMinor) {
            $allocated[$creatorId] = intdiv($target * $basisMinor, $total);

            if ($creatorId !== $finalCreator) {
                $floored += $allocated[$creatorId];
            }
        }

        // The final (highest creator_id) creator absorbs the exact remainder:
        // the sum is ALWAYS the target — the rounding rule the per-creator
        // floors of the defect could not provide.
        $allocated[$finalCreator] = $target - $floored;

        return $allocated;
    }
}
