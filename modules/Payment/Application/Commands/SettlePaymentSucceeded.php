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
use Modules\Payment\Domain\Contracts\PaymentLateRecoveryRepositoryInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Entities\PaymentLateRecovery;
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
 *   5. ORDER ELIGIBILITY (F-02, financial P0 wave): the canonical order
 *      state decides the outcome — pending_payment -> guarded markPaid
 *      (the normal pipeline: order.paid fires, Finance settles); paid
 *      -> payment-side-stands skip (replay); ANY OTHER state (expired /
 *      cancelled / payment_failed / ...) -> the LATE-PAYMENT RECOVERY
 *      path: the verified transaction row records the captured reality,
 *      the attempt moves to SUCCEEDED only when the guard allows (a
 *      sweep-expired attempt stays terminal — the anomaly rides the
 *      recovery case), a durable payment_late_recoveries row is
 *      created (idempotent by provider movement identity), the
 *      payment.succeeded outbox event is NEVER emitted for an ineligible
 *      order (no order.paid, no finance settlement of an expired order),
 *      and the settlement returns LATE_RECOVERY — the deterministic
 *      recovery workflow (spark payment:late-recovery) owns the
 *      disposition. The captured funds are never silently treated as a
 *      normal successful payment.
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
        private readonly PaymentLateRecoveryRepositoryInterface $lateRecoveries,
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

            // (4) Attempt status machine: SUCCEEDED only through a
            // guard-legal edge. A terminal attempt that was NEVER
            // succeeded (sweep-expired / cancelled / failed) KEEPS its
            // terminal state on the recovery path — the anomaly is
            // carried by the recovery case, not by re-labelling the
            // attempt. (F-02.)
            $attemptWasTerminal = $attempt->status !== PaymentAttemptStatus::SUCCEEDED
                && ! in_array($attempt->status, [PaymentAttemptStatus::INITIATED, PaymentAttemptStatus::REDIRECTED], true);

            if (! $attemptWasTerminal && $attempt->status !== PaymentAttemptStatus::SUCCEEDED) {
                TransitionGuard::assert(
                    $attempt->statusValue(),
                    PaymentAttemptStatus::SUCCEEDED->value,
                    PaymentAttemptStatus::MAP,
                    $context,
                );

                $this->attempts->updateStatus($attemptId, PaymentAttemptStatus::SUCCEEDED);
            }

            // (5) ORDER ELIGIBILITY (F-02): the canonical order state
            // decides — normal markPaid, replay skip, or the late-payment
            // recovery path. The re-read happens INSIDE this transaction
            // (the attempt row lock already serializes settlement
            // writers; markPaid's own conditional transition serializes
            // against the expiry sweep's markExpired).
            $orderStatus = (string) ($this->orderSnapshot->orderWithItems($orderId)?->order['status'] ?? '');
            $orderEligible = $orderStatus === 'pending_payment';
            $orderPaidFamily = in_array($orderStatus, ['paid', 'partially_refunded', 'refunded'], true);

            if (! $orderEligible && ! $orderPaidFamily) {
                // Expired / cancelled / payment_failed / unknown: the
                // captured money landed against an INELIGIBLE order —
                // the late-payment recovery outcome, never a normal
                // successful payment.
                return $this->applyLateRecovery(
                    $db,
                    $attempt,
                    $transactionId,
                    $orderId,
                    $providerTxnId,
                    $auditContext,
                    $withinTransaction,
                );
            }

            if ($orderEligible) {
                try {
                    $this->orderStatus->markPaid($orderId, $providerTxnId, $this->clock->now());
                } catch (InvalidTransitionException $exception) {
                    // Lost the pending_payment window to a CONCURRENT
                    // writer between the snapshot read and markPaid's
                    // conditional update. Re-read the canonical state
                    // INSIDE the transaction: the paid family is a
                    // replay (payment side stands); anything else is a
                    // late capture (recovery).
                    $racedStatus = (string) ($this->orderSnapshot->orderWithItems($orderId)?->order['status'] ?? '');

                    if (! in_array($racedStatus, ['paid', 'partially_refunded', 'refunded'], true)) {
                        log_message(
                            'error',
                            '[payment] order #{id} left pending_payment mid-settlement ({msg}); routing the captured payment to late-payment recovery.',
                            ['id' => $orderId, 'msg' => $exception->getMessage()],
                        );

                        return $this->applyLateRecovery(
                            $db,
                            $attempt,
                            $transactionId,
                            $orderId,
                            $providerTxnId,
                            $auditContext,
                            $withinTransaction,
                        );
                    }

                    log_message(
                        'info',
                        '[payment] order #{id} raced past pending_payment during settlement ({msg}); payment side stands.',
                        ['id' => $orderId, 'msg' => $exception->getMessage()],
                    );
                }
            } else {
                // Paid family replay: the order was already paid by the
                // canonical settlement — payment side stands (the event +
                // audit below ride the replay, as before F-02).
                log_message(
                    'info',
                    '[payment] settlement of attempt #{attemptId} met order #{id} already in "{status}"; payment side stands.',
                    ['attemptId' => $attemptId, 'id' => $orderId, 'status' => $orderStatus],
                );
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

    /**
     * F-02 late-payment recovery outcome: the money WAS captured against
     * an ineligible (expired/cancelled/...) order. Inside the CALLER'S
     * still-open transaction this commits ONLY:
     *   - the idempotent payment_late_recoveries case (UNIQUE provider
     *     movement identity — a repeated webhook/reconciliation run
     *     resolves to the SAME row; the return reports which run
     *     created it);
     *   - the 'payment.late_capture_detected' audit row;
     * then commits the verified transaction row recorded moments before
     * in the SAME boundary. NEVER: order markPaid, payment.succeeded
     * outbox event, finance settlement — the captured funds are never
     * treated as a normal successful payment for an ineligible order.
     *
     * @param array<string, mixed> $auditContext
     * @param Closure|null $withinTransaction caller effect joined into the
     *                                        SAME boundary (webhook: processed_at stamp)
     */
    private function applyLateRecovery(
        \CodeIgniter\Database\BaseConnection $db,
        \Modules\Payment\Domain\Entities\PaymentAttempt $attempt,
        int $transactionId,
        int $orderId,
        string $providerTxnId,
        array $auditContext,
        ?Closure $withinTransaction,
    ): SettlementResult {
        $created = $this->lateRecoveries->insertIfAbsent(PaymentLateRecovery::detect(
            orderId: $orderId,
            attemptId: (int) $attempt->id,
            provider: $attempt->provider,
            providerTxnId: $providerTxnId,
            amountMinor: (int) $attempt->amountMinor,
            currency: (string) $attempt->currency,
            detectedAt: $this->clock->nowString(),
        ));

        $this->audit->record(
            'payment.late_capture_detected',
            'payment_transaction',
            $transactionId,
            [
                'order_id'        => $orderId,
                'attempt_id'      => (int) $attempt->id,
                'attempt_ref'     => $attempt->attemptRef,
                'provider'        => $attempt->provider,
                'provider_txn_id' => $providerTxnId,
                'amount_minor'    => (int) $attempt->amountMinor,
                'currency'        => (string) $attempt->currency,
                'attempt_status'  => $attempt->statusValue(),
                'case_created'    => $created ? 1 : 0,
            ] + $auditContext,
        );

        if ($withinTransaction !== null) {
            // The caller's joined effect (the webhook's processed_at
            // stamp) rides the SAME recovery boundary — the event is
            // dispositioned exactly once with its recovery outcome.
            $withinTransaction();
        }

        // Silent-failure check + three-valued commit — the same outcome
        // discipline as the normal path (the recovery case must never
        // commit through a flagged transaction either).
        if ($db->transStatus() === false) {
            throw new \RuntimeException('a late-recovery settlement write failed silently (transStatus flagged).');
        }

        try {
            if ($db->transCommit() === false) {
                $db->transRollback();

 throw SettlementFailure::commitRefused('payment_attempts#' . (string) $attempt->id);
            }
        } catch (SettlementFailure $typed) {
            throw $typed;
        } catch (Throwable $commitFailure) {
            // transCommit() itself threw: the outcome may have landed —
            // NEVER claim a rollback, never claim success (the same
            // ambiguity discipline as the main path).
            throw SettlementFailure::commitAmbiguous('payment_attempts#' . (string) $attempt->id, $commitFailure);
        }

        log_message(
            'error',
            '[payment] LATE CAPTURE against ineligible order #{id} ({amount} {currency}, provider txn "{txn}"): '
            . 'recovery case recorded; no order/payment.succeeded/finance settlement — resolve via payment:late-recovery.',
            [
                'id'      => $orderId,
                'amount'  => (int) $attempt->amountMinor,
                'currency' => (string) $attempt->currency,
                'txn'     => $providerTxnId,
            ],
        );

        return SettlementResult::lateRecovery($transactionId);
    }
}
