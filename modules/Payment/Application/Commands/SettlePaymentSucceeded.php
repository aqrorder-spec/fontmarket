<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Closure;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Modules\Payment\Application\Exceptions\SettlementFailure;
use Modules\Payment\Application\DTO\SettlementResult;
use Modules\Payment\Domain\Contracts\PaymentAttemptRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Domain\Events\PaymentSucceeded;
use Throwable;

/**
 * THE payment-succeeded settlement protocol (session-19, F-09/F-10): the
 * single serialization point both settlement writers — webhook
 * payment_succeeded processing and reconciliation synchronization — go
 * through. One method, one lock, one transaction, one outcome vocabulary.
 *
 * Protocol (every step inside ONE database transaction):
 *   1. transBegin() — a false return is a typed failure before any write;
 *   2. lockForUpdate(attemptId): MySQL/InnoDB SELECT ... FOR UPDATE on the
 *      payment_attempts row — concurrent settlement writers BLOCK here
 *      (SQLite lane: plain re-read; file-level serialization already holds);
 *   3. canonical state re-read AFTER the lock: findForAttempt —
 *      verified row already present → ALREADY_SETTLED (clean close, zero
 *      writes); pending row → TransitionGuard-guarded markVerified; no row
 *      → domain provider-txn identity guard → recordVerified insert
 *      (schema uniques attempt_id + provider_txn_id back the guards);
 *   4. attempt status machine → SUCCEEDED (TransitionGuard-guarded);
 *   5. guarded order markPaid (past pending_payment is logged and
 *      skipped — the payment side stands; the order machine owns the
 *      no-double-paid-transition invariant);
 *   6. payment.succeeded outbox + audit row (caller-specific action and
 *      context), plus the caller's in-transaction callback (the webhook's
 *      processed_at stamp) — one atomic boundary;
 *   7. commit with three-valued outcome: transStatus() pre-check (the
 *      silent-failure mode), transCommit() true → COMMITTED; false →
 *      rollback + typed commitRefused (NOT synchronized); a thrown commit
 *      → typed commitAmbiguous (never claimed committed, never claimed
 *      rolled back).
 *
 * Amount/currency for the verified row are taken from the LOCKED attempt
 * row — the trusted persisted snapshot (both entry paths validate the
 * external report against the order snapshot BEFORE settling; the row
 * itself never re-trusts the report).
 *
 * @covers PAY-003 PAY-004 PAY-006
 */
final class SettlePaymentSucceeded
{
    public function __construct(
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
        private readonly OrderStatusMutationInterface $orderStatus,
        private readonly PaymentAttemptRepositoryInterface $attempts,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param string $auditAction  'payment.verified_paid' (webhook) | 'payment.reconciled' (reconciliation)
     * @param array<string, mixed> $auditContext extra audit fields (refs/values only, no secrets)
     * @param Closure|null $withinTransaction caller effect joined into the SAME
     *                                        transaction after the common writes
     *                                        (webhook: processed_at stamp)
     */
    public function settle(
        int $attemptId,
        string $providerTxnId,
        ?string $providerEventId,
        string $auditAction,
        array $auditContext,
        ?Closure $withinTransaction = null,
    ): SettlementResult {
        $context = 'payment_attempts#' . $attemptId;

        $db = db_connect();

        if ($db->transBegin() === false) {
            throw SettlementFailure::transactionNotOpened($context);
        }

        // Phase marker: 'effects' until a commit is attempted; decides the
        // catch arm (rollback vs ambiguous-commit no-rollback).
        $phase = 'effects';

        try {
            // (2) Serialization point: the attempt row lock.
            $attempt = $this->attempts->lockForUpdate($attemptId);

            if ($attempt === null) {
                throw new \RuntimeException(sprintf('%s vanished between scan and settlement.', $context));
            }

            // (3) Canonical state re-read AFTER the lock.
            $existing = $this->transactions->findForAttempt($attemptId);

            if ($existing !== null && $existing->status === PaymentTransactionStatus::VERIFIED) {
                // Raced a webhook/worker between the cheap pre-check and the
                // lock: the settlement exists — zero writes, clean close.
                $db->transRollback();

                return SettlementResult::alreadySettled((int) $existing->id);
            }

            $orderId = (int) $attempt->orderId;

            if ($existing === null) {
                // Domain-side provider-transaction identity guard (the
                // schema UNIQUE provider_txn_id backs it under races).
                $held = $this->transactions->findByProviderTxnId($attempt->provider, $providerTxnId);

                if ($held !== null) {
                    // The provider transaction settled ANOTHER attempt (or
                    // this one earlier): no second settlement, clean close.
                    $db->transRollback();

                    return SettlementResult::alreadySettled((int) $held->id);
                }

                $transactionId = $this->transactions->insert(
                    PaymentTransaction::recordVerified(
                        attemptId: $attemptId,
                        provider: $attempt->provider,
                        providerTxnId: $providerTxnId,
                        providerEventId: $providerEventId,
                        orderId: $orderId,
                        amountMinor: (int) $attempt->amountMinor,
                        currency: (string) $attempt->currency,
                        verifiedAt: $this->clock->nowString(),
                    ),
                );
            } else {
                TransitionGuard::assert(
                    $existing->statusValue(),
                    PaymentTransactionStatus::VERIFIED->value,
                    PaymentTransactionStatus::MAP,
                    'payment_transactions#' . (string) $existing->id,
                );

                $this->transactions->markVerified(
                    (int) $existing->id,
                    $providerTxnId,
                    $this->clock->nowString(),
                );

                $transactionId = (int) $existing->id;
            }

            // (4) Attempt status machine.
            if ($attempt->status !== PaymentAttemptStatus::SUCCEEDED) {
                TransitionGuard::assert(
                    $attempt->statusValue(),
                    PaymentAttemptStatus::SUCCEEDED->value,
                    PaymentAttemptStatus::MAP,
                    $context,
                );

                $this->attempts->updateStatus($attemptId, PaymentAttemptStatus::SUCCEEDED);
            }

            // (5) Order side: markPaid only while pending_payment (a
            // concurrent/replay transition is logged and skipped — the
            // payment side stands; the order machine rejects double-paid).
            $orderStatus = (string) ($this->orderSnapshot->orderWithItems($orderId)?->order['status'] ?? '');

            if ($orderStatus === 'pending_payment') {
                try {
                    $this->orderStatus->markPaid($orderId, $providerTxnId, $this->clock->now());
                } catch (InvalidTransitionException $exception) {
                    log_message(
                        'info',
                        '[payment] order #{id} raced past pending_payment during settlement ({msg}); payment side stands.',
                        ['id' => $orderId, 'msg' => $exception->getMessage()],
                    );
                }
            }

            // (6) Outbox + audit + the caller's joined effect.
            $this->outbox->append(new PaymentSucceeded(
                $orderId,
                $attempt->attemptRef,
                $attempt->provider,
                (int) $attempt->amountMinor,
                (string) $attempt->currency,
                $this->clock->now(),
            ));

            $this->audit->record(
                $auditAction,
                'payment_transaction',
                $transactionId,
                [
                    'order_id'    => $orderId,
                    'attempt_ref' => $attempt->attemptRef,
                    'provider'   => $attempt->provider,
                    'amount_minor' => (int) $attempt->amountMinor,
                    'currency'    => (string) $attempt->currency,
                ] + $auditContext,
            );

            if ($withinTransaction !== null) {
                $withinTransaction();
            }

            // (7a) Silent-failure check: CI4 flags failed statements on
            // transStatus() without throwing (unless transException is on)
            // — a flagged transaction must never be committed.
            if ($db->transStatus() === false) {
                throw new \RuntimeException('a settlement write failed silently (transStatus flagged).');
            }

            // (7b) Commit — three-valued outcome.
            $phase = 'commit';

            if ($db->transCommit() === false) {
                // Commit refused (deadlock 1213 path: the server already
                // rolled back). The transaction is definitively NOT
                // committed — close it and surface a typed failure.
                $db->transRollback();

                throw SettlementFailure::commitRefused($context);
            }

            return SettlementResult::committed($transactionId);
        } catch (SettlementFailure $typed) {
            // Already-typed commit-phase failure (commitRefused rolled the
            // refused transaction back itself): surface as-is.
            throw $typed;
        } catch (Throwable $failure) {
            if ($phase === 'effects') {
                // Failure during the writes (or a thrown BEGIN-side
                // artifact): the transaction is open and uncommitted —
                // roll back and surface the typed effect failure.
                $db->transRollback();

                throw SettlementFailure::effectFailure($context, $failure);
            }

            // $phase === 'commit': transCommit() itself threw — the outcome
            // may have landed. NEVER claim a rollback and NEVER claim
            // success; surface the ambiguity.
            throw SettlementFailure::commitAmbiguous($context, $failure);
        }
    }
}
