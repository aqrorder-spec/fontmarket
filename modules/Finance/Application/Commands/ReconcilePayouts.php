<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Time\Clock;
use Modules\Finance\Config\FinanceRules;
use Modules\Finance\Domain\Contracts\PayoutReconciliationItemRepositoryInterface;
use Modules\Finance\Domain\Contracts\PayoutTransactionRepositoryInterface;
use Modules\Finance\Domain\Entities\PayoutReconciliationItem;
use Modules\Finance\Domain\Entities\PayoutTransaction;
use Modules\Finance\Domain\Enums\ReconciliationItemStatus;

/**
 * Reconcile payouts (FIN-006, SHOULD): book-vs-provider comparison for
 * 'sent' payout transfers — the payout-analogue of the Payment module's
 * PAY-006 payment reconciliation.
 *
 * DEC-006/011 (fake provider TBD): there is no real provider API yet, so
 * the "observation" is a provider echo of the booked amount — observed ===
 * expected → 'matched'. The seam is deliberately shaped like a real
 * provider lookup: swap fakeObserve() for a provider adapter and the
 * mismatch path lights up unchanged. Items are created 'pending', then
 * transitioned pending→matched|mismatched through the guarded status
 * machine.
 *
 * Manual retry surface: `php spark finance:reconcile-payouts [limit]`.
 *
 * @covers FIN-006
 */
final class ReconcilePayouts
{
    public function __construct(
        private readonly PayoutTransactionRepositoryInterface $payoutTransactions,
        private readonly PayoutReconciliationItemRepositoryInterface $reconciliationItems,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param int $limit batch bound (default FinanceRules::RECONCILE_BATCH_LIMIT)
     *
     * @return int number of payout transactions reconciled this run
     */
    public function handle(int $limit = FinanceRules::RECONCILE_BATCH_LIMIT): int
    {
        $limit = max(1, min($limit, FinanceRules::RECONCILE_BATCH_LIMIT * 10));

        $sent = $this->payoutTransactions->listSentOlderThan(
            FinanceRules::RECONCILE_WINDOW_SECONDS,
            $limit,
        );

        $reconciled = 0;
        $now        = $this->clock->now();

        foreach ($sent as $transfer) {
            $observed = $this->fakeObserve($transfer);

            $item = PayoutReconciliationItem::new(
                $transfer->id,
                $transfer->amountMinor,
                $transfer->currency,
                PayoutReconciliationItem::SOURCE_PROVIDER,
                $now,
            );

            $itemId = $this->reconciliationItems->insert($item);

            // pending → matched|mismatched (guarded machine, invariant 13).
            $observedStatus = $observed === $transfer->amountMinor
                ? ReconciliationItemStatus::Matched->value
                : ReconciliationItemStatus::Mismatched->value;

            ReconciliationItemStatus::assertTransition(
                ReconciliationItemStatus::Pending->value,
                $observedStatus,
                sprintf('reconciliation_item #%d', $itemId),
            );

            $this->reconciliationItems->updateObservation(
                $item->withObservation(
                    $observed,
                    $transfer->providerRef,
                    $now,
                ),
            );

            $reconciled++;
        }

        if ($reconciled > 0) {
            log_message('info', '[finance] reconciled {count} sent payout transfer(s).', ['count' => $reconciled]);
        }

        return $reconciled;
    }

    /**
     * Fake provider observation (DEC-006/011): echoes the booked amount so
     * every fake reconciliation matches. NEEDS_REVIEW when a real provider
     * adapter lands — replace with the provider's reported transfer amount.
     */
    private function fakeObserve(PayoutTransaction $transfer): int
    {
        return $transfer->amountMinor;
    }
}
