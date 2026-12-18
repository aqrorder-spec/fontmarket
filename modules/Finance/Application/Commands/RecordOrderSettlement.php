<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Identity\OpaqueId;
use Common\Money\Money;
use Common\Time\Clock;
use Modules\Finance\Config\FinanceRules;
use Modules\Finance\Domain\Contracts\CommissionRuleRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\DTO\OrderWithItems;

/**
 * Record the ledger settlement for a paid order (FIN-001/002; subscribed to
 * 'order.paid').
 *
 * Flow: OrderSnapshotQuery->orderWithItems(orderId) → skip when null or not
 * paid; idempotent per (order_id, 'order_settlement') (invariant 6); then per
 * DISTINCT creator of the order items:
 *   creator account:  credit gross_sales G, debit platform_fee F
 *   platform account: debit gross_sales G, credit platform_fee F,
 *                     credit creator_payable (G - F)
 * — one ledger_transactions row (kind order_settlement, order_id, currency,
 * commission snapshot) plus its entries appended in ONE database
 * transaction (LedgerTransactionRepositoryInterface::appendTransaction).
 *
 * Fee basis: the committed ITEM-level fee_minor values from the Order
 * snapshot (order.fee_minor is the order-level roll-up — FIN-001 requires
 * per-creator splits, so item fees are summed per creator). The commission
 * CONFIG (rate bps + rule version, or the DEC-010 default 0 bps) is
 * snapshotted into commission_config_snapshot — history never rewrites.
 *
 * Audited: 'finance.order_settlement_recorded'.
 *
 * @covers FIN-001 FIN-002
 */
final class RecordOrderSettlement
{
    /** Order statuses that imply a payment happened (snapshot-time check). */
    private const PAID_STATUSES = ['paid', 'fulfilled', 'completed'];

    public function __construct(
        private readonly OrderSnapshotQueryInterface $orderSnapshotQuery,
        private readonly CommissionRuleRepositoryInterface $commissionRules,
        private readonly LedgerAccountRepositoryInterface $accounts,
        private readonly LedgerTransactionRepositoryInterface $transactions,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return int number of creators settled (0 = skipped: unknown order,
     *             non-paid status, or already-recorded settlement)
     */
    public function handle(int $orderId): int
    {
        $snapshot = $this->orderSnapshotQuery->orderWithItems($orderId);

        if ($snapshot === null) {
            log_message('error', '[finance] settlement skipped: order #{id} not found.', ['id' => $orderId]);

            return 0;
        }

        if (! in_array((string) ($snapshot->order['status'] ?? ''), self::PAID_STATUSES, true)) {
            log_message('error', '[finance] settlement skipped: order #{id} status is not paid.', ['id' => $orderId]);

            return 0;
        }

        // Idempotency (invariant 6): one settlement per (order, kind).
        if ($this->transactions->findByOrderAndKind($orderId, LedgerTransactionKind::ORDER_SETTLEMENT) !== null) {
            return 0;
        }

        $currency = (string) ($snapshot->order['currency'] ?? '');

        if ($currency === '') {
            log_message('error', '[finance] settlement skipped: order #{id} has no currency.', ['id' => $orderId]);

            return 0;
        }

        [$perCreatorGross, $perCreatorFee] = $this->aggregatePerCreator($snapshot);

        if ($perCreatorGross === []) {
            log_message('error', '[finance] settlement skipped: order #{id} has no creator items.', ['id' => $orderId]);

            return 0;
        }

        $ruleSnapshot = $this->commissionSnapshot($currency);
        $platform     = $this->accounts->findOrCreatePlatformAccount($currency);
        $createdAt    = $this->clock->now();

        $entries = [];

        foreach ($perCreatorGross as $creatorId => $grossMinor) {
            $feeMinor   = $perCreatorFee[$creatorId] ?? 0;
            $creator    = $this->accounts->findOrCreateCreatorAccount($creatorId, $currency);
            $payable    = Money::fromMinor($grossMinor, $currency)->subtract(
                Money::fromMinor($feeMinor, $currency),
            );

            // Creator side: earnings credited, commission withheld (debit).
            $entries[] = LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, $grossMinor, $currency, $createdAt);
            $entries[] = LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PLATFORM_FEE, $feeMinor, $currency, $createdAt);

            // Platform side (mirror): cash in, commission revenue, payable owed.
            $entries[] = LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::GROSS_SALES, $grossMinor, $currency, $createdAt);
            $entries[] = LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PLATFORM_FEE, $feeMinor, $currency, $createdAt);
            $entries[] = LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::CREATOR_PAYABLE, $payable->minor, $currency, $createdAt);
        }

        $transaction = LedgerTransaction::new(
            'LT-' . OpaqueId::generate()->__toString(),
            LedgerTransactionKind::ORDER_SETTLEMENT,
            $currency,
            $orderId,
            null,
            null,
            $ruleSnapshot,
            $createdAt,
        );

        $transactionId = $this->transactions->appendTransaction($transaction, $entries);

        $this->audit->record(
            'finance.order_settlement_recorded',
            'ledger_transaction',
            $transactionId,
            [
                'order_id'      => $orderId,
                'creators'      => count($perCreatorGross),
                'currency'      => $currency,
                'rate_bps'      => $ruleSnapshot['rate_bps'] ?? 0,
                'correlation'   => 'finance.settlement',
            ],
        );

        return count($perCreatorGross);
    }

    /**
     * Sum item totals + item fees per DISTINCT creator of the snapshot items.
     *
     * @param OrderWithItems $snapshot
     *
     * @return array{0: array<int, int>, 1: array<int, int>} [gross per creator, fee per creator]
     */
    private function aggregatePerCreator(OrderWithItems $snapshot): array
    {
        $gross = [];
        $fee   = [];

        foreach ($snapshot->items as $item) {
            $creatorId = (int) ($item['creator_id'] ?? 0);

            if ($creatorId <= 0) {
                continue;
            }

            $gross[$creatorId] = ($gross[$creatorId] ?? 0) + (int) ($item['total_minor'] ?? 0);
            $fee[$creatorId]   = ($fee[$creatorId] ?? 0) + (int) ($item['fee_minor'] ?? 0);
        }

        return [$gross, $fee];
    }

    /**
     * Commission config snapshot (FIN-001): active rule (currency-specific
     * before any-currency) or the DEC-010 default 0 bps — rate + config
     * version recorded at transaction time.
     *
     * @return array<string, int|string|bool>
     */
    private function commissionSnapshot(string $currency): array
    {
        $rule = $this->commissionRules->activeRuleFor($currency);

        if ($rule === null) {
            return [
                'default'  => true,
                'rule_id'  => 0,
                'rate_bps' => FinanceRules::DEFAULT_COMMISSION_BPS,
                'version'  => 0,
            ];
        }

        return [
            'default'  => false,
            'rule_id'  => $rule->id,
            'rate_bps' => $rule->rateBps,
            'version'  => $rule->version,
        ];
    }
}
