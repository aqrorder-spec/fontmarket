<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Config\Database;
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
 * approved→processed (TransitionGuard); inside ONE database transaction
 * (transStart/transComplete):
 *   - insert payout_transactions (status 'sent', provider_ref),
 *   - append the payout ledger transaction (kind payout, payout_ref) with
 *     entries (category payout):
 *       creator account:  debit payout A  (payable shrinks)
 *       platform account: credit payout A  (liability released)
 *   - mark the request processed (processed_at + provider_ref).
 *
 * The PROVIDER TRANSFER itself is out of scope for the MVP (DEC-006/011:
 * fake provider TBD) — this command only records the outbound attempt;
 * ReconcilePayouts closes the loop (FIN-006). Emits 'finance.payout_completed'
 * (transactional outbox, appended after the commit like the Order module
 * pattern) and audits 'finance.payout_processed'.
 *
 * @covers FIN-005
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
     * @throws \Common\State\InvalidTransitionException illegal state change
     */
    public function handle(int $payoutRequestId, ?string $providerRef = null): void
    {
        $request = $this->payoutRequests->find($payoutRequestId);

        if ($request === null) {
            throw PayoutRequestNotFound::forId($payoutRequestId);
        }

        PayoutRequestStatus::assertTransition(
            $request->status,
            PayoutRequestStatus::Processed->value,
            sprintf('payout_request #%d', $payoutRequestId),
        );

        $now = $this->clock->now();
        $db  = Database::connect();
        $db->transStart();

        $ledgerTransactionId = 0;

        try {
            $transfer = PayoutTransaction::new(
                $payoutRequestId,
                $request->amountMinor,
                $request->currency,
                $providerRef,
                $now,
            );

            $this->payoutTransactions->insert($transfer);

            $creator  = $this->accounts->findOrCreateCreatorAccount($request->creatorId, $request->currency);
            $platform = $this->accounts->findOrCreatePlatformAccount($request->currency);

            $payoutEntries = [
                LedgerEntry::new($creator->id, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PAYOUT, $request->amountMinor, $request->currency, $now),
                LedgerEntry::new($platform->id, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PAYOUT, $request->amountMinor, $request->currency, $now),
            ];

            $transaction = LedgerTransaction::new(
                'LT-' . OpaqueId::generate()->__toString(),
                LedgerTransactionKind::PAYOUT,
                $request->currency,
                null,
                null,
                $request->payoutRef,
                null,
                $now,
            );

            $ledgerTransactionId = $this->transactions->appendTransaction($transaction, $payoutEntries);

            $this->payoutRequests->updateStatus(
                $request
                    ->withProviderRef($providerRef, $now)
                    ->withStatus(PayoutRequestStatus::Processed->value, $now),
            );

            $db->transComplete();
        } catch (\Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }

        // Outbox + audit after commit (mirrors the Order module command
        // pattern; the transactional-outbox writer batches its own flush).
        $this->outbox->append(new PayoutCompleted(
            $request->payoutRef,
            $request->creatorId,
            $request->amountMinor,
            $request->currency,
            $providerRef,
            $now,
        ));

        $this->audit->record(
            'finance.payout_processed',
            'payout_request',
            $payoutRequestId,
            [
                'payout_ref'    => $request->payoutRef,
                'creator_id'    => $request->creatorId,
                'amount_minor'  => $request->amountMinor,
                'currency'      => $request->currency,
                'provider_ref'  => $providerRef,
                'ledger_txn_id' => $ledgerTransactionId,
            ],
        );
    }
}
