<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Identity\OpaqueId;
use Common\Money\Money;
use Common\Money\SupportedCurrencies;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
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
 * F-03 (financial P0 wave) — the PLATFORM-FUNDED COUPON subsidy leg
 * (ADR-0019 'platform' is the accepted policy): when the order carries a
 * coupon discount D (order-level discount_minor > 0) funded by the
 * platform, the creator basis stays the UNDISCOUNTED item gross (the
 * seller is whole by design) and the settlement books the platform's
 * funding cost EXPLICITLY: platform account DEBIT promotion_expense D.
 * The reconciliation equation (fee=0, the current DEC-010 TBD posture):
 *   creator_payable credits (G) - promotion_expense debits (D) == captured total (T)
 * — the ledger reconciles to the money the buyer actually paid, and the
 * discount never disappears between Checkout and Finance. An order
 * carrying a coupon snapshot with an UNSUPPORTED funding source is HELD
 * from settlement (error log + audit row, return 0) — never silently
 * settled as a zero discount.
 *
 * Fee basis: the committed ITEM-level fee_minor values from the Order
 * snapshot (order.fee_minor is the order-level roll-up — FIN-001 requires
 * per-creator splits, so item fees are summed per creator). The commission
 * CONFIG (rate bps + rule version, or the DEC-010 default 0 bps) is
 * snapshotted into commission_config_snapshot — history never rewrites.
 *
 * Audited: 'finance.order_settlement_recorded'; a currency the canonical
 * marketplace policy does not support is HELD fail-closed
 * ('finance.settlement_held_currency_invalid' — FIN-CP02/F04, the
 * P2-RR-08 vocabulary mirrored from the refund lane).
 *
 * FIN-CP02/F05: the whole booking (account resolution, entries, ledger
 * append, audit row) commits inside ONE AtomicTransaction boundary —
 * an audit-write failure rolls the settlement back ENTIRELY (the
 * refund/payout lane symmetry; the pre-batch audit-after-commit could
 * leave a settled ledger without its audit trail).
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

        $currency = strtoupper(trim((string) ($snapshot->order['currency'] ?? '')));

        if ($currency === '') {
            log_message('error', '[finance] settlement skipped: order #{id} has no currency.', ['id' => $orderId]);

            return 0;
        }

        // F04 (FIN-CP02): the canonical marketplace currency whitelist is
        // re-asserted at the settlement lane BEFORE any account/ledger side
        // effect — Common\Money\SupportedCurrencies (IDR+USD, owner decision
        // 2026-12-22) is THE policy, reused, never a second allowlist. The
        // canonicalized value above is the ONLY currency that flows
        // downstream (accounts, entries, transaction, audit). An unsupported
        // stored currency HOLDS fail-closed as an auditable outcome — never a
        // reinterpretation, never a foreign-currency ledger bucket.
        if (! SupportedCurrencies::isSupported($currency)) {
            log_message(
                'error',
                '[finance] settlement HELD for order #{id}: currency "{currency}" is not supported by the canonical marketplace currency policy.',
                ['id' => $orderId, 'currency' => $currency],
            );

            $this->audit->record(
                'finance.settlement_held_currency_invalid',
                'order',
                $orderId,
                [
                    'order_id'   => $orderId,
                    'currency'   => $currency,
                    'correlation' => 'finance.settlement',
                ],
            );

            return 0;
        }

        [$perCreatorGross, $perCreatorFee] = $this->aggregatePerCreator($snapshot);

        if ($perCreatorGross === []) {
            log_message('error', '[finance] settlement skipped: order #{id} has no creator items.', ['id' => $orderId]);

            return 0;
        }

        // F-03: the coupon funding decision — read from the IMMUTABLE
        // order snapshot, never from live coupon configuration.
        $discountMinor = (int) ($snapshot->order['discount_minor'] ?? 0);
        $couponSnapshot = $snapshot->order['coupon_snapshot'] ?? null;
        $couponSnapshot = is_array($couponSnapshot) ? $couponSnapshot : null;

        if ($discountMinor > 0) {
            $fundingSource = (string) ($couponSnapshot['funding_source'] ?? '');

            if ($fundingSource === '') {
                // Legacy pre-F-03 snapshots carry no funding_source field —
                // ADR-0019's ACCEPTED policy ('platform') governed every
                // couponed order this ledger ever settled, so the posture
                // is DOCUMENTED, not guessed. Logged for observability.
                log_message(
                    'info',
                    '[finance] order #{id} discount {discount} carries a legacy coupon snapshot without funding_source; settling under the ADR-0019 platform-funded policy.',
                    ['id' => $orderId, 'discount' => $discountMinor],
                );
            } elseif ($fundingSource !== FinanceRules::COUPON_FUNDING_PLATFORM) {
                // Unknown/unsupported policy: HOLD the settlement for
                // review — never silently treat the discount as zero.
                log_message(
                    'error',
                    '[finance] settlement HELD for order #{id}: coupon funding source "{funding}" is not the accepted platform policy.',
                    ['id' => $orderId, 'funding' => $fundingSource],
                );

                $this->audit->record(
                    'finance.settlement_held_unknown_funding',
                    'order',
                    $orderId,
                    [
                        'order_id'        => $orderId,
                        'discount_minor'  => $discountMinor,
                        'funding_source'  => $fundingSource,
                    ],
                );

                return 0;
            }
        }

        // D17-BUILD-01 (TAX-001): the order's own locked tax_minor — the
        // confirm-time snapshot, read from the immutable order row (never
        // recomputed here; a nonzero value books the separate
        // tax-liability leg below).
        $taxMinor = (int) ($snapshot->order['tax_minor'] ?? 0);

        $ruleSnapshot = $this->commissionSnapshot($currency);

        // F05 (FIN-CP02): the booking boundary — account resolution, the
        // entries construction, the ledger append and the audit row commit
        // together (AtomicTransaction, the refund/payout lane shape; the
        // nested transStart inside appendTransaction joins this boundary by
        // CI4's depth counter). An audit-write failure now rolls the ledger
        // append AND the lazily-created account rows back — never a settled
        // ledger without its audit trail.
        return AtomicTransaction::run(
            'order_settlement#' . $orderId,
            function () use ($orderId, $currency, $perCreatorGross, $perCreatorFee, $discountMinor, $taxMinor, $ruleSnapshot): int {
                $platform  = $this->accounts->findOrCreatePlatformAccount($currency);
                $createdAt = $this->clock->now();

                $entries = [];

                foreach ($perCreatorGross as $creatorId => $grossMinor) {
                    $feeMinor = $perCreatorFee[$creatorId] ?? 0;
                    $creator  = $this->accounts->findOrCreateCreatorAccount($creatorId, $currency);
                    $payable  = Money::fromMinor($grossMinor, $currency)->subtract(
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

                // F-03 — the platform-funded subsidy leg: the platform absorbed
                // the buyer discount D; its cost books EXPLICITLY (platform
                // account only — never on creator accounts, never in the creator
                // payable computation). The reconciliation equation:
                //   creator_payable credits - promotion_expense debits == captured total
                // holds under the fee=0 DEC-010 TBD posture the ledger documents.
                if ($discountMinor > 0) {
                    $entries[] = LedgerEntry::new(
                        $platform->id,
                        LedgerEntry::DIRECTION_DEBIT,
                        LedgerEntryCategory::PROMOTION_EXPENSE,
                        $discountMinor,
                        $currency,
                        $createdAt,
                    );
                }

                // D17-BUILD-01 (TAX-001): the separate tax-liability leg —
                // the collected tax books as a LIABILITY the platform owes
                // onward (platform account credit), NEVER revenue and never
                // mixed with creator royalty (the creator math above is
                // untouched by it). The reconciliation equation extends:
                //   Σcreator_payable − Σpromotion_expense + Σtax_liability == captured total
                // (fee=0 posture; the captured total includes the tax the
                // buyer paid). Zero-tax orders book nothing here (the
                // historical shape stays exactly as it was).
                if ($taxMinor > 0) {
                    $entries[] = LedgerEntry::new(
                        $platform->id,
                        LedgerEntry::DIRECTION_CREDIT,
                        LedgerEntryCategory::TAX_LIABILITY,
                        $taxMinor,
                        $currency,
                        $createdAt,
                    );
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
                        'tax_minor'     => $taxMinor,
                        'discount_minor' => $discountMinor,
                        'funding_source' => $discountMinor > 0 ? FinanceRules::COUPON_FUNDING_PLATFORM : null,
                        'correlation'   => 'finance.settlement',
                    ],
                );

                return count($perCreatorGross);
            },
        );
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
