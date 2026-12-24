<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\Time\Clock;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Application\DTO\RefundView;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\OrderNotPayable;
use Modules\Payment\Domain\Exceptions\RefundNotPossible;
use Throwable;
use Common\Tx\AtomicTransaction;

/**
 * Refund processing use case (PAY-007: refund as a SEPARATE
 * transaction + ledger adjustment).
 *
 * handle() flow:
 *   1. resolve the order snapshot — a refund requires a paid-ish order
 *      (paid | partially_refunded); other states throw
 *      RefundNotPossible, a missing order OrderNotPayable;
 *   2. require the order's VERIFIED payment transaction (the refund
 *      moves money the provider actually captured — the original row
 *      is never rewritten or deleted);
 *   3. F-04 (financial P0 wave) — the SERIALIZED reservation boundary:
 *      ONE AtomicTransaction locks the payment-transaction row FOR
 *      UPDATE (the shared refund-cap anchor EVERY refund entry point
 *      uses — manual command, refund webhook, reconciliation),
 *      re-reads the cumulative refunded+reserved total INSIDE the
 *      boundary, enforces the cap (the new refund must fit the
 *      unrefunded remainder of the paid total), and inserts the
 *      refund row (status 'requested' = the RESERVATION) with the
 *      'finance.refund_requested' audit row — two concurrent refund
 *      operations can never both pass the remaining-balance check;
 *   4. call the provider OUTSIDE any DB transaction
 *      (gateway->refund on the original provider_txn_id); a transport
 *      failure leaves the reservation OPEN (the conservative posture:
 *      an ambiguous outcome — e.g. a timeout — never releases capacity;
 *      over-reservation is safe, under-reservation is not; a DEFINITIVE
 *      provider rejection releases through the 'rejected' terminal
 *      transition in step 6, and reconciliation/manual rejection can
 *      release exactly once);
 *   5. settle the refund row in a SECOND DB transaction:
 *        'processed' -> requested -> processed + processed_at +
 *          provider_refund_id + markRefundPartial/markRefundFull by
 *          amount vs paid total + finance.refund_processed outbox
 *          event + 'finance.refund_processed' audit row (a row already
 *          processed by a converging webhook settles as a no-op — one
 *          refund operation, one movement, never two rows);
 *        'approved'  -> requested -> approved +
 *          finance.refund_approved event + audit row (the money
 *          movement closes later through a refund_processed webhook);
 *        anything else -> requested -> rejected (terminal, audited —
 *          the reservation releases exactly once).
 *
 * Permission note (frozen-seam contract): the FINANCE_REFUNDS_PROCESS
 * permission check belongs to the CALLING surface — the future Admin
 * module (wave 6) gates its own endpoint; this internal command takes
 * the explicit actor id for the audit trail only. Do not call it from
 * an unauthenticated surface.
 *
 * Ledger seam (PAY-007 note): the ledger adjustment/reversal entry
 * itself is Finance module territory (wave 5) — Finance derives it from
 * the finance.refund_processed event payload; no module writes
 * another module's tables.
 *
 * @covers PAY-007
 */
final class ProcessRefund
{
    /** Order states a refund may be initiated against (PRD §6.6). */
    private const REFUNDABLE_ORDER_STATUSES = ['paid', 'partially_refunded'];

    public function __construct(
        private readonly OrderSnapshotQueryInterface $orderSnapshot,
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly RefundRepositoryInterface $refunds,
        private readonly FinalizeRefundOperation $finalizer,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws OrderNotPayable     order missing
     * @throws RefundNotPossible   not a refundable state / no verified transaction / amount out of bounds
     * @throws GatewayUnavailable  provider refund call failed
     */
    public function handle(int $actorUserId, int $orderId, int $amountMinor, string $reason): RefundView
    {
        // (1) Snapshot + refundable-state gate.
        $snapshot = $this->orderSnapshot->orderWithItems($orderId);

        if ($snapshot === null) {
            throw OrderNotPayable::forMissingOrder($orderId);
        }

        $order = $snapshot->order;
        $status = (string) ($order['status'] ?? '');

        if (! in_array($status, self::REFUNDABLE_ORDER_STATUSES, true)) {
            throw RefundNotPossible::forState($orderId, $status);
        }

        $paidTotalMinor = (int) ($order['total_minor'] ?? 0);

        // (2) Verified transaction precondition (PAY-007). The row read
        // here is ADVISORY (id + shape); the SERIALIZED re-read inside
        // the reservation boundary below is the authority.
        $transaction = $this->transactions->findVerifiedForOrder($orderId);

        if ($transaction === null) {
            throw RefundNotPossible::forMissingTransaction($orderId);
        }

        if ($amountMinor <= 0 || $amountMinor > $paidTotalMinor) {
            throw RefundNotPossible::forAmount($amountMinor, $paidTotalMinor);
        }

        $reason = $reason === '' ? null : substr($reason, 0, 191);

        // (3) F-04 — the SERIALIZED reservation boundary: lock the
        // payment-transaction row (the shared refund-cap anchor), re-read
        // the cumulative refunded+reserved total INSIDE, enforce the cap,
        // and insert the refund row (requested = the reservation) — all
        // inside ONE three-valued-commit transaction. Two concurrent
        // refund operations for the same payment serialize here: the
        // loser sees the winner's reservation in the re-read and is
        // refused — the cap can never be exceeded under concurrency.
        //
        // P1-RF-02 follow-up (retry & recovery): the reservation carries
        // first_provider_request_at = NOW, committed BEFORE the first
        // outbound provider call (spec §3.3 — the idempotency-key retention
        // window anchor; a retry never resets it; a crash between this
        // commit and the call only ever expires the window EARLY, which is
        // safe). Legacy rows predating this column are backfilled from
        // created_at by the migration — never from "now".
        $refund = Refund::request(
            refundRef: 'RF-' . OpaqueId::generate(),
            paymentTransactionId: (int) $transaction->id,
            orderId: $orderId,
            amountMinor: $amountMinor,
            currency: $transaction->currency,
            provider: $transaction->provider,
            reason: $reason,
            actorId: $actorUserId,
            firstProviderRequestAt: $this->clock->nowString(),
        );

        $refundId = AtomicTransaction::run(
            'refunds#' . $refund->refundRef,
            function () use ($refund, $actorUserId, $orderId, $amountMinor, $transaction, $paidTotalMinor): int {
                // The cap anchor: the payment transaction row, locked.
                $locked = $this->transactions->lockForUpdate((int) $transaction->id);

                if ($locked === null || $locked->statusValue() !== 'verified') {
                    throw RefundNotPossible::forMissingTransaction($orderId);
                }

                // The cumulative bound against the CANONICAL state:
                // every non-rejected refund row (requested | approved |
                // processed) is a reservation against the paid total —
                // a concurrent operation's uncommitted/committed row
                // is visible here because its writer held this same
                // anchor lock while inserting.
                $refundedMinor = $this->refunds->refundedTotalMinorFor((int) $transaction->id);

                if ($amountMinor + $refundedMinor > $paidTotalMinor) {
                    throw RefundNotPossible::forCumulativeOverRefund($amountMinor, $refundedMinor, $paidTotalMinor);
                }

                $insertedId = $this->refunds->insert($refund);

                $this->audit->record(
                    'finance.refund_requested',
                    'refund',
                    $insertedId,
                    [
                        'order_id'      => $orderId,
                        'refund_ref'    => $refund->refundRef,
                        'actor_id'      => $actorUserId,
                        'amount_minor'  => $amountMinor,
                        'currency'      => $transaction->currency,
                    ],
                );

                return $insertedId;
            },
        );

        // (5) Provider call OUTSIDE the DB transaction.
        // P1-RF-02 (financial P1 follow-up, Batch B): the reservation's
        // persisted refundRef rides the request — the adapter sends the
        // deterministic providerRequestId ("refund-" + refundRef, a
        // pure function of persisted state: any retry of THIS operation
        // re-derives the SAME key; two distinct operations never share
        // one) and the refundRef as the provider correlation field.
        try {
            $result = $this->gateway->refund(new RefundGatewayRequest(
                providerTxnId: (string) $transaction->providerTxnId,
                amountMinor: $amountMinor,
                currency: $transaction->currency,
                reason: $reason ?? 'refund',
                refundRef: $refund->refundRef,
                providerRequestId: RefundGatewayRequest::deriveProviderRequestId($refund->refundRef),
            ));
        } catch (Throwable $failure) {
            // The request stands 'requested' for manual reconciliation;
            // the provider call failure is surfaced, nothing rolled back
            // that was not already committed deliberately. The ambiguous
            // timeout posture (instruction §3.4 #9): the reservation stays
            // OPEN — the operator retries the EXACT operation (its key
            // re-derives from the persisted refundRef); after the
            // provider's retention window the refund-resource lookup /
            // manual reconciliation take over — never a NEW operation for
            // a lost response.
            throw GatewayUnavailable::forFailure($this->gateway->provider(), $failure->getMessage());
        }

        // (6) Settlement through THE canonical finalization path
        // (P1-RF-02 follow-up, WP-4): FinalizeRefundOperation owns the
        // F-04 lock order, the identity agreement, the guarded transition,
        // the order mutation, the outbox event, the audit row, and the
        // idempotent no-op when a CONVERGING webhook closed the row while
        // our provider call was in flight.
        return $this->settle($refundId, $refund, $transaction->id, $result->refundId, $result->status);
    }

    /**
     * Settlement: delegates to the shared FinalizeRefundOperation — the
     * one canonical finalization every refund terminal transition flows
     * through (manual settle, webhook convergence, same-operation retry,
     * provider-resource recovery). A row already closed by a
     * CONVERGING refund webhook settles as a no-op — one refund
     * operation, one movement, never two rows.
     */
    private function settle(
        int $refundId,
        Refund $refund,
        int $paymentTransactionId,
        string $providerRefundId,
        string $gatewayStatus,
    ): RefundView {
        // P1-RF-02 follow-up: an UNKNOWN provider status (adapter answers
        // 'unresolved') is NOT a definitive rejection — the reservation
        // stays OPEN with the movement id anchored (a later recovery GETs
        // the exact resource); never a terminal guess (spec §3.2).
        if ($gatewayStatus === 'unresolved') {
            return $this->finalizer->anchorUnresolved(new FinalizeRefund(
                refundRef: $refund->refundRef,
                paymentTransactionId: $paymentTransactionId,
                providerRefundId: $providerRefundId,
                to: RefundStatus::REQUESTED,
                origin: 'manual',
            ));
        }

        $to = match ($gatewayStatus) {
            'processed' => RefundStatus::PROCESSED,
            'approved'  => RefundStatus::APPROVED,
            default     => RefundStatus::REJECTED,
        };

        return $this->finalizer->finalize(new FinalizeRefund(
            refundRef: $refund->refundRef,
            paymentTransactionId: $paymentTransactionId,
            providerRefundId: $providerRefundId,
            to: $to,
            origin: 'manual',
        ));
    }
}
