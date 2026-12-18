<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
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
     * Pro-rata split of the aggregate refund by per-creator gross share of
     * the order; remainder goes to the last creator (deterministic).
     *
     * @param \Modules\Order\Application\DTO\OrderWithItems $snapshot
     *
     * @return array<int, int> creatorId => refund share in minor units
     */
    private function splitPerCreator(\Modules\Order\Application\DTO\OrderWithItems $snapshot, int $amountMinor): array
    {
        $gross = [];

        foreach ($snapshot->items as $item) {
            $creatorId = (int) ($item['creator_id'] ?? 0);

            if ($creatorId <= 0) {
                continue;
            }

            $gross[$creatorId] = ($gross[$creatorId] ?? 0) + (int) ($item['total_minor'] ?? 0);
        }

        $totalGross = array_sum($gross);

        if ($totalGross <= 0) {
            return [];
        }

        $shares = [];
        $lastCreator = null;

        foreach ($gross as $creatorId => $grossMinor) {
            $lastCreator = $creatorId;
            $shares[$creatorId] = intdiv($amountMinor * $grossMinor, $totalGross);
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
