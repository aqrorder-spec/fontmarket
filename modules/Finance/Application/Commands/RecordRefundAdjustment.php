<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Modules\Finance\Config\FinanceRules;
use Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;

/**
 * Record the ledger refund adjustment (FIN-002; subscribed to
 * 'finance.refund_processed', payload: refund_ref / order_id / amount_minor /
 * currency — emitted by the Payment module after a refund is processed).
 *
 * Per-creator split: the event carries the AGGREGATE refund amount; the
 * order snapshot's per-creator gross shares split it pro-rata, with the
 * rounding remainder assigned to the LAST creator (deterministic; the exact
 * per-creator refund policy is PRD-silent — NEEDS_REVIEW when the Payment
 * module starts emitting per-item refund payloads).
 *
 * Booked as a SEPARATE ledger transaction (kind refund_adjustment,
 * refund_ref) with entries (category refund):
 *   creator account:  debit refund R_i   (payable shrinks)
 *   platform account: credit refund R_i  (mirrored)
 *
 * F-03 (financial P0 wave) — the reversal basis for COUPONED orders:
 * the refund amount R is buyer money out of the CAPTURED total T; the
 * creator's payable was booked on the UNDISCOUNTED basis (ADR-0019:
 * platform-funded), so each refund reverses the creator's payable
 * PRO-RATA TO THE CAPTURED TOTAL — a FULL refund (R == T) reverses the
 * creator's ENTIRE payable (and the platform's promotion_expense
 * subsidy leg exactly); a partial refund reverses the proportional
 * slice. The platform's subsidy reversal books as platform account
 * CREDIT promotion_expense (proportional; exact on full refund). The
 * per-creator split is deterministic (intdiv + remainder to the LAST
 * creator; the subsidy leg floors — exact when R == T).
 *
 * Idempotent per (refund_ref, 'refund_adjustment') (invariant 6). Audited:
 * 'finance.refund_adjustment_recorded'.
 *
 * @covers FIN-002
 */
final class RecordRefundAdjustment
{
    public function __construct(
        private readonly OrderSnapshotQueryInterface $orderSnapshotQuery,
        private readonly LedgerAccountRepositoryInterface $accounts,
        private readonly LedgerTransactionRepositoryInterface $transactions,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return int number of creators adjusted (0 = skipped: bad payload,
     *             unknown order, or already-recorded adjustment)
     */
    public function handle(string $refundRef, int $orderId, int $amountMinor, string $currency): int
    {
        if ($refundRef === '' || $orderId <= 0 || $amountMinor <= 0 || $currency === '') {
            log_message('error', '[finance] refund adjustment skipped: incomplete refund payload.');

            return 0;
        }

        // Idempotency (invariant 6): one adjustment per (refund_ref, kind).
        if ($this->transactions->findByRefAndKind($refundRef, LedgerTransactionKind::REFUND_ADJUSTMENT) !== null) {
            return 0;
        }

        $snapshot = $this->orderSnapshotQuery->orderWithItems($orderId);

        if ($snapshot === null) {
            log_message('error', '[finance] refund adjustment skipped: order #{id} not found.', ['id' => $orderId]);

            return 0;
        }

        $shares = $this->splitPerCreator($snapshot, $amountMinor);

        if ($shares === []) {
            log_message('error', '[finance] refund adjustment skipped: order #{id} has no creator items.', ['id' => $orderId]);

            return 0;
        }

        $platform = $this->accounts->findOrCreatePlatformAccount($currency);
        $createdAt = $this->clock->now();

        $entries = [];

        foreach ($shares as $creatorId => $shareMinor) {
            if ($shareMinor <= 0) {
                continue;
            }

            $creator = $this->accounts->findOrCreateCreatorAccount($creatorId, $currency);

            $entries[] = LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::REFUND, $shareMinor, $currency, $createdAt);
            $entries[] = LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::REFUND, $shareMinor, $currency, $createdAt);
        }

        // F-03: reverse the platform-funded subsidy PROPORTIONALLY to the
        // refund — a full refund (R == T) reverses the ENTIRE
        // promotion_expense leg (the discount returned to the platform with
        // the buyer money); a partial refund reverses the proportional slice
        // (floor rounding — exact on the full refund).
        $discountMinor = (int) ($snapshot->order['discount_minor'] ?? 0);
        $capturedTotal = (int) ($snapshot->order['total_minor'] ?? 0);

        if ($discountMinor > 0 && $capturedTotal > 0) {
            $couponSnapshot = $snapshot->order['coupon_snapshot'] ?? null;
            $couponSnapshot = is_array($couponSnapshot) ? $couponSnapshot : null;
            $fundingSource  = (string) ($couponSnapshot['funding_source'] ?? FinanceRules::COUPON_FUNDING_PLATFORM);

            if ($fundingSource === FinanceRules::COUPON_FUNDING_PLATFORM) {
                $subsidyReversal = $amountMinor >= $capturedTotal
                    ? $discountMinor
                    : intdiv($amountMinor * $discountMinor, $capturedTotal);

                if ($subsidyReversal > 0) {
                    $entries[] = LedgerEntry::new(
                        $platform->id,
                        LedgerEntry::DIRECTION_CREDIT,
                        LedgerEntryCategory::PROMOTION_EXPENSE,
                        $subsidyReversal,
                        $currency,
                        $createdAt,
                    );
                }
            }
        }

        if ($entries === []) {
            return 0;
        }

        $transaction = LedgerTransaction::new(
            'LT-' . OpaqueId::generate()->__toString(),
            LedgerTransactionKind::REFUND_ADJUSTMENT,
            $currency,
            $orderId,
            $refundRef,
            null,
            null,
            $createdAt,
        );

        $transactionId = $this->transactions->appendTransaction($transaction, $entries);

        $this->audit->record(
            'finance.refund_adjustment_recorded',
            'ledger_transaction',
            $transactionId,
            [
                'refund_ref'  => $refundRef,
                'order_id'    => $orderId,
                'amount_minor' => $amountMinor,
                'currency'    => $currency,
                'creators'    => count($shares),
            ],
        );

        return count($shares);
    }

    /**
     * F-03 reversal basis:
     *   - NON-COUPONED orders (discount 0): the ORIGINAL gross-share split
     *     (R * G_i / G_total; remainder to the last creator) — unchanged
     *     behavior, the dormant-fee asymmetry keeps its existing
     *     NEEDS_REVIEW posture.
     *   - COUPONED orders (discount D > 0, platform-funded per ADR-0019):
     *     the refund R is buyer money out of the CAPTURED total T; each
     *     creator's payable (undiscounted basis G_i - F_i) reverses
     *     PRO-RATA TO T — a FULL refund (R == T) reverses each creator's
     *     ENTIRE payable exactly, and the platform's subsidy reverses
     *     exactly (see the promotion_expense leg above).
     *
     * @param \Modules\Order\Application\DTO\OrderWithItems $snapshot
     *
     * @return array<int, int> creatorId => refund share in minor units
     */
    private function splitPerCreator(\Modules\Order\Application\DTO\OrderWithItems $snapshot, int $amountMinor): array
    {
        $gross    = [];
        $payable  = [];

        foreach ($snapshot->items as $item) {
            $creatorId = (int) ($item['creator_id'] ?? 0);

            if ($creatorId <= 0) {
                continue;
            }

            $itemGross = (int) ($item['total_minor'] ?? 0);
            $itemFee   = (int) ($item['fee_minor'] ?? 0);

            $gross[$creatorId]   = ($gross[$creatorId] ?? 0) + $itemGross;
            $payable[$creatorId] = ($payable[$creatorId] ?? 0) + max(0, $itemGross - $itemFee);
        }

        $totalGross = array_sum($gross);

        if ($totalGross <= 0) {
            return [];
        }

        $discountMinor = (int) ($snapshot->order['discount_minor'] ?? 0);
        $capturedTotal = (int) ($snapshot->order['total_minor'] ?? 0);

        // NON-COUPONED: the original gross-share basis, unchanged.
        if ($discountMinor <= 0 || $capturedTotal <= 0) {
            return $this->shares($gross, $totalGross, $amountMinor);
        }

        // COUPONED (F-03): the payable basis normalized by the captured
        // total — a full refund reverses each creator's entire payable.
        return $this->shares($payable, $capturedTotal, $amountMinor);
    }

    /**
     * Deterministic pro-rata split of the aggregate refund amount over a
     * per-creator basis; remainder to the LAST creator (the sum of shares
     * always equals the aggregate refund amount).
     *
     * @param array<int, int> $basis      creatorId => basis value
     * @param int             $denominator the normalizing total
     * @param int             $amountMinor the aggregate refund amount
     *
     * @return array<int, int>
     */
    private function shares(array $basis, int $denominator, int $amountMinor): array
    {
        if ($denominator <= 0) {
            return [];
        }

        $shares = [];
        $lastCreator = null;

        foreach ($basis as $creatorId => $basisMinor) {
            $lastCreator = $creatorId;
            $shares[$creatorId] = intdiv($amountMinor * $basisMinor, $denominator);
        }

        // Rounding remainder to the last creator (deterministic split; the
        // sum of shares always equals the aggregate refund amount).
        $remainder = $amountMinor - array_sum($shares);

        if ($remainder > 0 && $lastCreator !== null) {
            $shares[$lastCreator] += $remainder;
        }

        return $shares;
    }
}
