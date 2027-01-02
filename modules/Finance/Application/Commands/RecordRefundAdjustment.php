<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Identity\OpaqueId;
use Common\Money\SupportedCurrencies;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Finance\Config\FinanceRules;
use Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface;
use Modules\Finance\Domain\Contracts\RefundAllocationRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Entities\RefundAllocation;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Finance\Domain\Services\RefundAllocationMath;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\DTO\OrderWithItems;
use RuntimeException;

/**
 * Record the ledger refund adjustment (FIN-002; subscribed to
 * 'finance.refund_processed', payload: refund_ref / order_id / amount_minor /
 * currency — emitted by the Payment module after a refund is processed).
 *
 * P1-RF-01 (financial P1 follow-up, 2026-12-24; docs/plans/
 * 2026-12-24-financial-p1-refund-allocation.md; ADR-0031): CUMULATIVE
 * allocation replaces per-event independent flooring. Each event advances
 * the cumulative buyer refund R_c (the order-level ANCHOR row
 * finance_refund_allocations, serialized by lockForOrder's identity
 * locking read), and books ONLY the delta between the new cumulative
 * allocation and the previously APPLIED cumulative allocation — so any
 * partition of the same total refund converges to identical final totals:
 *
 *   subsidy_target(R_c)  = D when R_c == T, else floor(R_c * D / T)
 *   creator_target(R_c)  = R_c + subsidy_target(R_c)
 *   per-creator delta_i  = allocate(creator_target(R_c_after), basis)_i
 *                          - applied_i (STORED, never recomputed)
 *   invariant: cumulative_buyer_refund == cumulative_creator_reversal
 *              - cumulative_promotion_expense_reversal (EXACT, at every
 *              cumulative point; fee=0/tax=0 platform-funded scope)
 *
 * Booking shape (unchanged legs, delta amounts): one refund_adjustment
 * ledger transaction per refund_ref with entries:
 *   creator account:  debit refund delta_i    (payable shrinks)
 *   platform account: credit refund delta_i  (mirrored)
 *   platform account: credit promotion_expense subsidy_delta
 *
 * Serialization: ONE AtomicTransaction boundary per event; the allocation
 * identity lock is the FIRST stateful read — idempotency, allocation
 * deltas, ledger append, allocation state advance and audit row all
 * commit together or not at all. Cold anchor creation races resolve on
 * the UNIQUE (order_id) identity (one bounded redelivery retry).
 *
 * Fail-closed scope (DEC-010): couponed snapshots with fee>0 or tax>0
 * are HELD (audited, no booking) until a separately approved formula
 * exists; non-couponed orders keep the gross-share basis and the
 * dormant-fee NEEDS_REVIEW posture (NOT reopened per the P1 instruction).
 *
 * P2-RR-08 (financial P2 follow-up, 2026-12-25; docs/plans/
 * 2026-12-25-financial-p2-rr07-rr09-remediation.md; ADR-0036): both
 * currencies (event + immutable order snapshot) are canonicalized
 * EXACTLY ONCE and validated against the canonical marketplace policy
 * (Common\Money\SupportedCurrencies — reused, never a second
 * allowlist) BEFORE the idempotency check, the allocation anchor, and
 * every ledger write. Missing/empty/whitespace/malformed/unsupported
 * currencies and canonical disagreements fail CLOSED as auditable
 * held outcomes (currency_missing / currency_invalid /
 * currency_mismatch): no anchor, no cumulative advance, no ledger
 * transaction/entries, no account side effects — never a silent
 * reinterpretation of a missing snapshot currency as the event currency
 * (the old first-guard bypass). The canonical value is the ONLY value
 * that flows downstream (anchor, accounts, entries, transaction,
 * audit, comparisons); the anchor replay guard stays as defense in
 * depth.
 *
 * Idempotent per (refund_ref, 'refund_adjustment') (invariant 6; the
 * physical backstop is the ledger source_key UNIQUE). Audited:
 * 'finance.refund_adjustment_recorded'; held outcomes audit
 * 'finance.refund_adjustment_held_*'.
 *
 * @covers FIN-002 P1-RF-01
 */
final class RecordRefundAdjustment
{
    private const HOLD_PREFIX = 'finance.refund_adjustment_held_';

    public function __construct(
        private readonly OrderSnapshotQueryInterface $orderSnapshotQuery,
        private readonly LedgerAccountRepositoryInterface $accounts,
        private readonly LedgerTransactionRepositoryInterface $transactions,
        private readonly RefundAllocationRepositoryInterface $allocations,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return int number of creators adjusted (0 = skipped: bad payload,
     *             unknown order, already-recorded adjustment, or a HELD
     *             fail-closed outcome)
     */
    public function handle(string $refundRef, int $orderId, int $amountMinor, string $currency): int
    {
        // P2-RR-08: an EMPTY event currency is no longer part of the
        // malformed-payload silent skip — with an order id and refund
        // reference available the outcome must be an AUDITABLE held
        // event inside the boundary (adjust() validates and holds
        // currency_missing). Only a payload with no actionable anchors
        // (no refund reference, no order id, non-positive amount) skips
        // silently.
        if ($refundRef === '' || $orderId <= 0 || $amountMinor <= 0) {
            log_message('error', '[finance] refund adjustment skipped: incomplete refund payload.');

            return 0;
        }

        return AtomicTransaction::run(
            'refund-adjustment#' . $refundRef,
            function () use ($refundRef, $orderId, $amountMinor, $currency): int {
                return $this->adjust($refundRef, $orderId, $amountMinor, $currency);
            },
        );
    }

    private function adjust(string $refundRef, int $orderId, int $amountMinor, string $currency): int
    {
        // (1) The immutable order snapshot (plain read — snapshot data is
        // frozen; nothing below depends on its recency).
        $snapshot = $this->orderSnapshotQuery->orderWithItems($orderId);

        if ($snapshot === null) {
            log_message('error', '[finance] refund adjustment skipped: order #{id} not found.', ['id' => $orderId]);

            return 0;
        }

        // (1b) P2-RR-08 — the canonical currency validation, BEFORE the
        // idempotency check and ALL allocation-anchor/ledger work: both
        // currencies canonicalize EXACTLY ONCE here and validate against
        // THE canonical marketplace policy (Common\Money\SupportedCurrencies
        // — the IDR+USD owner decision of 2026-12-22 — reused, never a
        // second allowlist; PayPal's provider currency list is a PROVIDER
        // capability set, NOT the Finance policy). Missing, malformed, and
        // unsupported currencies and any canonical disagreement fail
        // CLOSED as auditable held outcomes — no anchor, no cumulative
        // advance, no ledger transaction/entries, no account side effects,
        // never a silent reinterpretation of a missing currency as the
        // event currency (the old first-guard bypass: an empty snapshot
        // currency sailed past a `!== ''` short-circuit into the anchor
        // path).
        $eventCurrency     = strtoupper(trim($currency));
        $snapshotCurrency = strtoupper(trim((string) ($snapshot->order['currency'] ?? '')));

        if ($eventCurrency === '' || $snapshotCurrency === '') {
            return $this->hold($orderId, $refundRef, 'currency_missing', [
                'order_id'          => $orderId,
                'refund_ref'        => $refundRef,
                'event_currency'    => $eventCurrency,
                'snapshot_currency' => $snapshotCurrency,
            ], 'a currency required by the refund adjustment is missing (the event currency or the order snapshot currency is absent, null, empty, or whitespace-only)');
        }

        if (! SupportedCurrencies::isSupported($eventCurrency) || ! SupportedCurrencies::isSupported($snapshotCurrency)) {
            return $this->hold($orderId, $refundRef, 'currency_invalid', [
                'order_id'          => $orderId,
                'refund_ref'        => $refundRef,
                'event_currency'    => $eventCurrency,
                'snapshot_currency' => $snapshotCurrency,
            ], 'a currency required by the refund adjustment is malformed or unsupported by the canonical marketplace currency policy (IDR, USD)');
        }

        if ($eventCurrency !== $snapshotCurrency) {
            return $this->hold($orderId, $refundRef, 'currency_mismatch', [
                'order_id'          => $orderId,
                'refund_ref'        => $refundRef,
                'event_currency'    => $eventCurrency,
                'snapshot_currency' => $snapshotCurrency,
            ], 'the refund event currency disagrees with the order snapshot currency');
        }

        // (2) Idempotency (invariant 6): one adjustment per (refund_ref,
        // kind) — INSIDE the boundary; the source_key UNIQUE is the
        // physical backstop when a racing duplicate slips past this read.
        if ($this->transactions->findByRefAndKind($refundRef, LedgerTransactionKind::REFUND_ADJUSTMENT) !== null) {
            return 0;
        }

        // (3) The per-creator basis over the frozen items (pure
        // aggregation; couponed orders allocate on the payable basis,
        // non-couponed on the gross basis — the existing economics).
        $basis = $this->aggregateBasis($snapshot);

        if ($basis->gross === []) {
            log_message('error', '[finance] refund adjustment skipped: order #{id} has no creator items.', ['id' => $orderId]);

            return 0;
        }

        $capturedTotal = (int) ($snapshot->order['total_minor'] ?? 0);
        $discountMinor = (int) ($snapshot->order['discount_minor'] ?? 0);
        $taxMinor      = (int) ($snapshot->order['tax_minor'] ?? 0);

        // (4) THE ANCHOR: the identity locking read (UNIQUE order_id + FOR
        // UPDATE on MySQLi, allocation row AND per-creator applied rows —
        // the F-06 snapshot-poisoning discipline) — the serialization
        // point for every concurrent refund event of this order. The
        // anchor (and every later write) carries the CANONICAL currency
        // value (P2-RR-08 — the only value that flows downstream).
        $allocation = $this->lockOrCreateAnchor($orderId, $eventCurrency, $capturedTotal, $discountMinor);

        // (4b) P1-RF-02 follow-up (WP-6) — the currency guard, REPLAY
        // edge (defense in depth, kept): the EXISTING allocation anchor's
        // currency is checked on replay against the canonical event
        // currency — an event of a different currency never advances
        // another currency's anchor.
        if ($allocation->currency !== $eventCurrency) {
            return $this->hold($orderId, $refundRef, 'currency_mismatch', [
                'order_id'          => $orderId,
                'refund_ref'        => $refundRef,
                'event_currency'    => $eventCurrency,
                'anchor_currency'   => $allocation->currency,
            ], 'the refund event currency disagrees with the allocation anchor currency');
        }

        // (5) Fail-closed gates (DEC-010 scope): a couponed snapshot with
        // fees or taxes has NO approved formula — HOLD, never guess. A
        // non-platform funding source mirrors the settlement posture.
        if ($discountMinor > 0) {
            if ($basis->feeTotal > 0 || $taxMinor > 0) {
                return $this->hold($orderId, $refundRef, 'unsupported_fee', [
                    'order_id'     => $orderId,
                    'refund_ref'   => $refundRef,
                    'fee_minor'    => $basis->feeTotal,
                    'tax_minor'    => $taxMinor,
                    'discount_minor' => $discountMinor,
                ], 'couponed refund accounting is only approved for fee=0/tax=0 (DEC-010); fee/tax snapshot HELD');
            }

            $fundingSource = $this->fundingSource($snapshot);

            if ($fundingSource !== null && $fundingSource !== FinanceRules::COUPON_FUNDING_PLATFORM) {
                return $this->hold($orderId, $refundRef, 'unsupported_funding', [
                    'order_id'      => $orderId,
                    'refund_ref'    => $refundRef,
                    'funding_source' => $fundingSource,
                ], 'coupon funding source "{funding}" is not the accepted platform policy');
            }
        }

        // (6) Anchor drift: the anchor snapshotted T/D at creation; the
        // order snapshot is immutable — any disagreement is corrupted
        // state: HELD, never re-baselined.
        if ($allocation->capturedTotalMinor !== $capturedTotal || $allocation->discountMinor !== $discountMinor) {
            return $this->hold($orderId, $refundRef, 'anchor_drift', [
                'order_id'        => $orderId,
                'refund_ref'      => $refundRef,
                'anchor_total'    => $allocation->capturedTotalMinor,
                'snapshot_total'  => $capturedTotal,
                'anchor_discount' => $allocation->discountMinor,
                'snapshot_discount' => $discountMinor,
            ], 'the allocation anchor disagrees with the immutable order snapshot');
        }

        // (7) Cumulative bounds: 0 <= R_c <= T — an event pushing the
        // cumulative refund past the captured total is corrupted state:
        // HELD (never clamped). A snapshot with NO captured total (the
        // degenerate legacy shape) keeps the historical no-cap posture for
        // NON-couponed orders (the buyer cap is Payment's enforcement);
        // couponed orders always carry a real total — the subsidy formula's
        // domain REQUIRES 0 <= R_c <= T.
        $cumulativeBefore = $allocation->cumulativeBuyerRefundMinor;
        $cumulativeAfter  = $cumulativeBefore + $amountMinor;

        if ($capturedTotal > 0 && $cumulativeAfter > $capturedTotal) {
            return $this->hold($orderId, $refundRef, 'over_cap', [
                'order_id'          => $orderId,
                'refund_ref'        => $refundRef,
                'cumulative_before' => $cumulativeBefore,
                'cumulative_after'  => $cumulativeAfter,
                'captured_total'    => $capturedTotal,
            ], 'the cumulative refund would exceed the captured total');
        }

        // (8) The cumulative targets and the deterministic allocation.
        $subsidyBefore = $allocation->cumulativeSubsidyReversalMinor;
        $subsidyAfter  = RefundAllocationMath::subsidyTarget($cumulativeAfter, $discountMinor, $capturedTotal);
        $subsidyDelta  = $subsidyAfter - $subsidyBefore;

        // D17-BUILD-01 (TAX-001): the tax-liability reversal for
        // NON-COUPONED taxed orders — the applied cumulative rides the
        // LEDGER itself (Σ the order's tax_liability debits — the anchor's
        // identity lock serializes concurrent refunds, so the read is
        // consistent inside this boundary). The delta heals any partial
        // undershoot at the full-refund boundary exactly (the
        // taxTarget/taxMinor boundary mirrors the subsidy/D one). The
        // couponed+tax scope is held ABOVE — this block only runs for
        // non-couponed taxed orders.
        $taxApplied = $this->transactions->appliedTaxLiabilityReversalMinor($orderId);
        $taxAfter   = RefundAllocationMath::taxTarget($cumulativeAfter, $taxMinor, $capturedTotal);
        $taxDelta   = $taxAfter - $taxApplied;

        if ($taxDelta < 0) {
            return $this->hold($orderId, $refundRef, 'negative_delta', [
                'order_id'     => $orderId,
                'refund_ref'   => $refundRef,
                'tax_delta'    => $taxDelta,
                'tax_applied'  => $taxApplied,
                'tax_target'   => $taxAfter,
            ], 'the tax-liability reversal delta is negative (corrupted cumulative state)');
        }

        $allocBasis = $discountMinor > 0 ? $basis->payable : $basis->gross;
        $target     = RefundAllocationMath::creatorReversalTarget($cumulativeAfter, $discountMinor, $capturedTotal);
        $allocated  = RefundAllocationMath::allocate($target, $allocBasis);

        $deltas = [];

        foreach ($allocated as $creatorId => $allocatedMinor) {
            $deltas[$creatorId] = $allocatedMinor - ($allocation->perCreatorApplied[$creatorId] ?? 0);
        }

        // (9) Monotonicity: the subsidy delta and every per-creator delta
        // must be non-negative, and the total creator reversal delta must
        // be positive (a healthy fresh event always books a positive total
        // delta — creator_target is strictly increasing in R_c); anything
        // else is corrupted state: HELD.
        $creatorReversalDelta = array_sum($deltas);

        if ($subsidyDelta < 0) {
            return $this->hold($orderId, $refundRef, 'negative_delta', [
                'order_id'      => $orderId,
                'refund_ref'    => $refundRef,
                'subsidy_delta' => $subsidyDelta,
            ], 'the subsidy reversal delta is negative (corrupted cumulative state)');
        }

        foreach ($deltas as $creatorId => $delta) {
            if ($delta < 0) {
                return $this->hold($orderId, $refundRef, 'negative_delta', [
                    'order_id'      => $orderId,
                    'refund_ref'    => $refundRef,
                    'creator_id'    => $creatorId,
                    'delta_minor'   => $delta,
                ], 'a derived allocation delta is negative (corrupted cumulative state)');
            }
        }

        if ($creatorReversalDelta <= 0) {
            return $this->hold($orderId, $refundRef, 'zero_delta', [
                'order_id'     => $orderId,
                'refund_ref'   => $refundRef,
                'creator_delta' => $creatorReversalDelta,
            ], 'the creator reversal delta is not positive (corrupted cumulative state)');
        }

        // (10) The entries: per-creator refund deltas (mirrored) + the
        // platform subsidy delta — one ledger transaction, same boundary.
        //
        // P1-RF-01 CI-feedback (run 51450559670): the accounts resolve
        // through the IDENTITY LOCKING reads (latest committed state, not
        // the pre-anchor REPEATABLE READ snapshot) with the findOrCreate
        // cold-create fallback INSIDE the boundary — a consistent read
        // here re-reads the pre-lock snapshot and races the concurrent
        // winner's account creation (the F-06 snapshot-poisoning class;
        // the lock ORDER stays anchor row -> account rows, so no cycle).
        $platform = $this->accounts->lockPlatformAccountForUpdate($eventCurrency)
            ?? $this->accounts->findOrCreatePlatformAccount($eventCurrency);
        $createdAt = $this->clock->now();
        $entries   = [];

        foreach ($deltas as $creatorId => $deltaMinor) {
            if ($deltaMinor <= 0) {
                continue;
            }

            $creator = $this->accounts->lockCreatorAccountForUpdate($creatorId, $eventCurrency)
                ?? $this->accounts->findOrCreateCreatorAccount($creatorId, $eventCurrency);

            $entries[] = LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::REFUND, $deltaMinor, $eventCurrency, $createdAt);
            $entries[] = LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::REFUND, $deltaMinor, $eventCurrency, $createdAt);
        }

        if ($subsidyDelta > 0) {
            $entries[] = LedgerEntry::new(
                $platform->id,
                LedgerEntry::DIRECTION_CREDIT,
                LedgerEntryCategory::PROMOTION_EXPENSE,
                $subsidyDelta,
                $eventCurrency,
                $createdAt,
            );
        }

        // D17-BUILD-01: the tax-liability reversal leg (platform DEBIT —
        // the collected-tax liability the platform owes onward shrinks as
        // the buyer is refunded; never on creator accounts).
        if ($taxDelta > 0) {
            $entries[] = LedgerEntry::new(
                $platform->id,
                LedgerEntry::DIRECTION_DEBIT,
                LedgerEntryCategory::TAX_LIABILITY,
                $taxDelta,
                $eventCurrency,
                $createdAt,
            );
        }

        if ($entries === []) {
            return $this->hold($orderId, $refundRef, 'zero_delta', [
                'order_id'   => $orderId,
                'refund_ref' => $refundRef,
            ], 'the adjustment produced no entries (corrupted cumulative state)');
        }

        $transaction = LedgerTransaction::new(
            'LT-' . OpaqueId::generate()->__toString(),
            LedgerTransactionKind::REFUND_ADJUSTMENT,
            $eventCurrency,
            $orderId,
            $refundRef,
            null,
            null,
            $createdAt,
        );

        $transactionId = $this->transactions->appendTransaction($transaction, $entries);

        // (11) The cumulative state advance — the SAME boundary: an
        // allocation state advance can never survive a failed ledger
        // append, and vice versa.
        $applied = $allocation->withApplied($cumulativeAfter, $subsidyAfter, $allocated);
        $this->allocations->saveApplied($applied);

        $this->audit->record(
            'finance.refund_adjustment_recorded',
            'ledger_transaction',
            $transactionId,
            [
                'refund_ref'                   => $refundRef,
                'order_id'                     => $orderId,
                'amount_minor'                 => $amountMinor,
                'currency'                     => $eventCurrency,
                'creators'                     => count($allocBasis),
                'cumulative_buyer_refund_before' => $cumulativeBefore,
                'cumulative_buyer_refund_after'  => $cumulativeAfter,
                'subsidy_reversal_delta'        => $subsidyDelta,
                'tax_reversal_delta'            => $taxDelta,
                'creator_reversal_delta'        => $creatorReversalDelta,
                'allocation_version'            => $applied->allocationVersion,
            ],
        );

        return count($allocBasis);
    }

    /**
     * The allocation anchor: the identity locking read, with the bounded
     * cold-create (the UNIQUE order_id identity backstops the insert
     * race; ONE redelivery-style retry covers the concurrent winner).
     */
    private function lockOrCreateAnchor(int $orderId, string $currency, int $capturedTotal, int $discountMinor): RefundAllocation
    {
        $allocation = $this->allocations->lockForOrder($orderId);

        if ($allocation !== null) {
            return $allocation;
        }

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            try {
                $this->allocations->insert(RefundAllocation::new(
                    $orderId,
                    $currency,
                    $capturedTotal,
                    $discountMinor,
                    $this->clock->now(),
                ));
            } catch (RuntimeException $collision) {
                // The concurrent winner created the anchor — fall through
                // to the locking re-read and continue on theirs.
                log_message(
                    'info',
                    '[finance] refund allocation anchor cold-create collided on order #{id} (attempt {n}); re-reading the winner\'s anchor.',
                    ['id' => $orderId, 'n' => $attempt],
                );
            }

            $allocation = $this->allocations->lockForOrder($orderId);

            if ($allocation !== null) {
                return $allocation;
            }
        }

        throw new RuntimeException(sprintf(
            'Refund allocation anchor unavailable for order #%d after the cold-create attempts.',
            $orderId,
        ));
    }

    /**
     * The per-creator basis over the frozen snapshot items.
     */
    private function aggregateBasis(OrderWithItems $snapshot): object
    {
        $gross   = [];
        $payable = [];
        $feeTotal = 0;

        foreach ($snapshot->items as $item) {
            $creatorId = (int) ($item['creator_id'] ?? 0);

            if ($creatorId <= 0) {
                continue;
            }

            $itemGross = (int) ($item['total_minor'] ?? 0);
            $itemFee   = (int) ($item['fee_minor'] ?? 0);

            $gross[$creatorId]    = ($gross[$creatorId] ?? 0) + $itemGross;
            $payable[$creatorId]  = ($payable[$creatorId] ?? 0) + max(0, $itemGross - $itemFee);
            $feeTotal            += $itemFee;
        }

        ksort($gross, SORT_NUMERIC);
        ksort($payable, SORT_NUMERIC);

        return new class ($gross, $payable, $feeTotal) {
            public function __construct(
                public readonly array $gross,
                public readonly array $payable,
                public readonly int $feeTotal,
            ) {
            }
        };
    }

    /**
     * The coupon funding source of the snapshot: null when absent or
     * non-couponed (legacy pre-F-03 snapshots settle under the ADR-0019
     * accepted platform policy — logged at settlement time; explicit
     * non-platform values are HELD by the caller).
     */
    private function fundingSource(OrderWithItems $snapshot): ?string
    {
        $couponSnapshot = $snapshot->order['coupon_snapshot'] ?? null;
        $couponSnapshot = is_array($couponSnapshot) ? $couponSnapshot : null;

        $funding = $couponSnapshot['funding_source'] ?? null;

        return is_string($funding) && $funding !== '' ? $funding : null;
    }

    /**
     * A fail-closed HELD outcome: one actionable audit row + error log,
     * no ledger movement, no allocation state advance (the operator's
     * queue — the event stays unbooked until the underlying state is
     * investigated and the event deliberately replayed).
     *
     * @param array<string, mixed> $context
     */
    private function hold(int $orderId, string $refundRef, string $reason, array $context, string $message): int
    {
        log_message('error', '[finance] refund adjustment HELD for {ref}: ' . $message, $context + ['refund_ref' => $refundRef]);

        $this->audit->record(
            self::HOLD_PREFIX . $reason,
            'order',
            $orderId,
            $context,
        );

        return 0;
    }
}
