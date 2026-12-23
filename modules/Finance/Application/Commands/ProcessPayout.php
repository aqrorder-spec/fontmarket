<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\State\InvalidTransitionException;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface;
use Modules\Finance\Domain\Contracts\PayoutRequestRepositoryInterface;
use Modules\Finance\Domain\Contracts\PayoutTransactionRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Entities\PayoutTransaction;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Finance\Domain\Enums\PayoutRequestStatus;
use Modules\Finance\Domain\Events\PayoutCompleted;
use Modules\Finance\Domain\Exceptions\PayoutRequestNotFound;

/**
 * Process an approved payout (FIN-005; invariant 13).
 *
 * approved→processed (TransitionGuard) — but validated against the
 * CANONICAL post-lock state, never the pre-transaction snapshot: the
 * whole move runs inside ONE three-valued-commit boundary
 * (AtomicTransaction — audit TXN-001/FIN-001/FIN-003, wave 3):
 *
 *   1. payout_request row LOCK FOR UPDATE (a parallel worker blocks
 *      here — the settlement protocol's discipline applied to payouts);
 *   2. canonical re-read + TransitionGuard on the POST-LOCK state;
 *   3. insert payout_transactions (status 'sent', provider_ref) — the
 *      UNIQUE(payout_request_id) anchor backs the double-worker race
 *      physically (FIN-SCHEMA-003, wave 2);
 *   4. append the payout ledger transaction (kind payout, payout_ref)
 *      with entries (category payout):
 *        creator account:  debit payout A  (payable shrinks)
 *        platform account: credit payout A  (liability released)
 *   5. mark the request processed — CONDITIONAL on the expected status
 *      (compare-and-set: zero rows -> typed transition failure);
 *   6. 'finance.payout_completed' outbox event + 'finance.payout_processed'
 *      audit row INSIDE the same transaction (FIN-003, wave 3: the
 *      outbox row rolls back with the business writes — invariant 15's
 *      transactional-outbox discipline, matching every other money
 *      command; the pre-wave-3 append-after-commit could leak the event
 *      for a payout whose writes rolled back);
 *   7. three-valued commit.
 *
 * The PROVIDER TRANSFER itself is out of scope for the MVP (DEC-006/011:
 * fake provider TBD) — this command only records the outbound attempt;
 * ReconcilePayouts closes the loop (FIN-006).
 *
 * @covers FIN-001 FIN-003 FIN-005
 */
final class ProcessPayout
{
    public function __construct(
        private readonly PayoutRequestRepositoryInterface $payoutRequests,
        private readonly PayoutTransactionRepositoryInterface $payoutTransactions,
        private readonly LedgerAccountRepositoryInterface $accounts,
        private readonly LedgerTransactionRepositoryInterface $transactions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws PayoutRequestNotFound unknown id
     * @throws InvalidTransitionException illegal state change (also when the
     *                                     canonical post-lock state raced past approved)
     */
    public function handle(int $payoutRequestId, ?string $providerRef = null): void
    {
        $request = $this->payoutRequests->find($payoutRequestId);

        if ($request === null) {
            throw PayoutRequestNotFound::forId($payoutRequestId);
        }

        $now = $this->clock->now();

        AtomicTransaction::run(
            'payout_request#' . $payoutRequestId,
            function () use ($request, $payoutRequestId, $providerRef, $now): void {
                // (1) FIN-001 (wave 3): serialize on the payout request row
                // — a parallel worker blocks until this boundary commits.
                $locked = $this->payoutRequests->lockForUpdate($payoutRequestId);

                if ($locked === null) {
                    throw new \RuntimeException(sprintf(
                        'payout_request #%d vanished between scan and processing.',
                        $payoutRequestId,
                    ));
                }

                // (2) Canonical post-lock state re-read — the guard runs
                // against what the database holds NOW, not the scan snapshot.
                PayoutRequestStatus::assertTransition(
                    $locked->status,
                    PayoutRequestStatus::Processed->value,
                    sprintf('payout_request #%d', $payoutRequestId),
                );

                // (3) Outbound movement record (UNIQUE(payout_request_id)
                // backs the double-worker race physically).
                $transfer = PayoutTransaction::new(
                    $payoutRequestId,
                    $locked->amountMinor,
                    $locked->currency,
                    $providerRef,
                    $now,
                );

                $this->payoutTransactions->insert($transfer);

                // (4) Ledger movement.
                $creator  = $this->accounts->findOrCreateCreatorAccount($locked->creatorId, $locked->currency);
                $platform = $this->accounts->findOrCreatePlatformAccount($locked->currency);

                $payoutEntries = [
                    LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PAYOUT, $locked->amountMinor, $locked->currency, $now),
                    LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PAYOUT, $locked->amountMinor, $locked->currency, $now),
                ];

                $transaction = LedgerTransaction::new(
                    'LT-' . OpaqueId::generate()->__toString(),
                    LedgerTransactionKind::PAYOUT,
                    $locked->currency,
                    null,
                    null,
                    $locked->payoutRef,
                    null,
                    $now,
                );

                $ledgerTransactionId = $this->transactions->appendTransaction($transaction, $payoutEntries);

                // (5) FIN-001 (wave 3): conditional status write — a raced
                // request moves NOTHING and surfaces the typed failure.
                $moved = $this->payoutRequests->updateStatus(
                    $locked
                        ->withProviderRef($providerRef, $now)
                        ->withStatus(PayoutRequestStatus::Processed->value, $now),
                    $locked->status,
                );

                if (! $moved) {
                    throw new InvalidTransitionException(
                        $locked->status,
                        PayoutRequestStatus::Processed->value,
                        'payout_request#' . $payoutRequestId,
                        'the payout raced past the expected state (conditional update moved 0 rows)',
                    );
                }

                // (6) FIN-003 (wave 3): outbox + audit INSIDE the boundary —
                // the event rolls back with the business writes.
                $this->outbox->append(new PayoutCompleted(
                    $locked->payoutRef,
                    $locked->creatorId,
                    $locked->amountMinor,
                    $locked->currency,
                    $providerRef,
                    $now,
                ));

                $this->audit->record(
                    'finance.payout_processed',
                    'payout_request',
                    $payoutRequestId,
                    [
                        'payout_ref'    => $locked->payoutRef,
                        'creator_id'    => $locked->creatorId,
                        'amount_minor'  => $locked->amountMinor,
                        'currency'      => $locked->currency,
                        'provider_ref'  => $providerRef,
                        'ledger_txn_id' => $ledgerTransactionId,
                    ],
                );
            },
        );
    }
}
