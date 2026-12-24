<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Identity\OpaqueId;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Modules\Payment\Application\DTO\RefundView;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Events\RefundApproved;
use Modules\Payment\Domain\Events\RefundProcessed;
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
        private readonly OrderStatusMutationInterface $orderStatus,
        private readonly PaymentGatewayInterface $gateway,
        private readonly PaymentTransactionRepositoryInterface $transactions,
        private readonly RefundRepositoryInterface $refunds,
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

        // (6) Settlement in a SECOND transaction.
        return $this->settle($refundId, $refund, $orderId, $amountMinor, $paidTotalMinor, $transaction->currency, $result->refundId, $result->status);
    }

    /**
     * Settlement: refund status transition + order-side mutation +
     * outbox event + audit row, all inside ONE database transaction.
     * A row already closed by a CONVERGING refund webhook (the same
     * provider movement confirmed while our provider call was in flight)
     * settles as a no-op — one refund operation, one movement, never two.
     */
    private function settle(
        int $refundId,
        Refund $refund,
        int $orderId,
        int $amountMinor,
        int $paidTotalMinor,
        string $currency,
        string $providerRefundId,
        string $gatewayStatus,
    ): RefundView {
        // P1-RF-02 follow-up: an UNKNOWN provider status (adapter answers
        // 'unresolved') is NOT a definitive rejection — the reservation
        // stays OPEN with the movement id anchored (a later recovery GETs
        // the exact resource); never a terminal guess (spec §3.2).
        if ($gatewayStatus === 'unresolved') {
            return $this->holdUnresolved($refundId, $refund, $orderId, $amountMinor, $currency, $providerRefundId);
        }

        $to = match ($gatewayStatus) {
            'processed' => RefundStatus::PROCESSED,
            'approved'  => RefundStatus::APPROVED,
            default     => RefundStatus::REJECTED,
        };

        return AtomicTransaction::run(
            'refunds#' . (string) $refundId,
            function () use ($refundId, $refund, $orderId, $amountMinor, $paidTotalMinor, $currency, $providerRefundId, $to): RefundView {
                // F-04 convergence re-read: a refund webhook for the SAME
                // provider movement may have closed this row while our
                // provider call was in flight — the canonical row decides,
                // never the in-memory copy.
                $current = $this->refunds->find($refundId) ?? $refund;

                if ($current->statusValue() === $to->value) {
                    log_message(
                        'info',
                        '[payment] refund {ref} already settled as "{status}" by a converging webhook; the manual settle is a no-op.',
                        ['ref' => $refund->refundRef, 'status' => $to->value],
                    );

                    return new RefundView(
                        refundId: $refundId,
                        refundRef: $refund->refundRef,
                        orderId: $orderId,
                        amountMinor: $amountMinor,
                        currency: $currency,
                        status: $to->value,
                        processedAt: $current->processedAt,
                    );
                }

                TransitionGuard::assert(
                    $current->statusValue(),
                    $to->value,
                    RefundStatus::MAP,
                    'refunds#' . (string) $refundId,
                );

                $processedAt = $to === RefundStatus::PROCESSED ? $this->clock->nowString() : null;
                $this->refunds->updateStatus($refundId, $to, $providerRefundId, $processedAt);

                if ($to === RefundStatus::PROCESSED) {
                    // Full refund closes the order's refund flow; partial
                    // keeps it open (PRD §6.6). An order raced into a refund
                    // state by a concurrent webhook is logged and skipped —
                    // the refund row itself stands.
                    try {
                        if ($amountMinor >= $paidTotalMinor) {
                            $this->orderStatus->markRefundFull($orderId, 'refund processed via provider');
                        } else {
                            $this->orderStatus->markRefundPartial($orderId, 'refund processed via provider');
                        }
                    } catch (InvalidTransitionException $exception) {
                        log_message(
                            'info',
                            '[payment] order #{id} already in a refund state ({msg}); refund row stands.',
                            ['id' => $orderId, 'msg' => $exception->getMessage()],
                        );
                    }

                    $this->outbox->append(new RefundProcessed(
                        $refund->refundRef,
                        $orderId,
                        $amountMinor,
                        $currency,
                        $this->clock->now(),
                    ));

                    $auditAction = 'finance.refund_processed';
                } elseif ($to === RefundStatus::APPROVED) {
                    $this->outbox->append(new RefundApproved(
                        $refund->refundRef,
                        $orderId,
                        $amountMinor,
                        $currency,
                        $this->clock->now(),
                    ));

                    $auditAction = 'finance.refund_approved';
                } else {
                    $auditAction = 'finance.refund_rejected';
                }

                $this->audit->record(
                    $auditAction,
                    'refund',
                    $refundId,
                    [
                        'order_id'           => $orderId,
                        'refund_ref'          => $refund->refundRef,
                        'provider_refund_id'  => $providerRefundId,
                        'amount_minor'        => $amountMinor,
                        'currency'            => $currency,
                    ],
                );

                return new RefundView(
                    refundId: $refundId,
                    refundRef: $refund->refundRef,
                    orderId: $orderId,
                    amountMinor: $amountMinor,
                    currency: $currency,
                    status: $to->value,
                    processedAt: $processedAt,
                );
            },
        );
    }

    /**
     * P1-RF-02 follow-up: the UNRESOLVED posture — an unknown provider
     * status leaves the reservation OPEN (conservative: over-reservation
     * is safe, an unjustified release is not) while anchoring the provider
     * movement id the response carried, so the recovery lane can later
     * GET the exact resource and converge it without a second POST.
     * Order mutation: none (no money provably moved). Outbox: none (the
     * finance events are terminal-state effects only).
     */
    private function holdUnresolved(
        int $refundId,
        Refund $refund,
        int $orderId,
        int $amountMinor,
        string $currency,
        string $providerRefundId,
    ): RefundView {
        return AtomicTransaction::run(
            'refunds#' . (string) $refundId,
            function () use ($refundId, $refund, $orderId, $amountMinor, $currency, $providerRefundId): RefundView {
                $current = $this->refunds->find($refundId) ?? $refund;

                // A CONVERGING webhook may have closed the row while the
                // provider call was in flight — the canonical row decides.
                if ($current->statusValue() !== 'requested' && $current->statusValue() !== 'approved') {
                    return new RefundView(
                        refundId: $refundId,
                        refundRef: $refund->refundRef,
                        orderId: $orderId,
                        amountMinor: $amountMinor,
                        currency: $currency,
                        status: $current->statusValue(),
                        processedAt: $current->processedAt,
                    );
                }

                if ($providerRefundId !== '' && $current->providerRefundId === null) {
                    $this->refunds->recordProviderRefundId($refundId, $providerRefundId);
                }

                $this->audit->record(
                    'payment.refund_unresolved',
                    'refund',
                    $refundId,
                    [
                        'order_id'            => $orderId,
                        'refund_ref'          => $refund->refundRef,
                        'provider_refund_id'  => $providerRefundId !== '' ? $providerRefundId : null,
                        'amount_minor'        => $amountMinor,
                        'currency'            => $currency,
                        'reason'              => 'provider answered an unknown refund status; reservation held open',
                    ],
                );

                return new RefundView(
                    refundId: $refundId,
                    refundRef: $refund->refundRef,
                    orderId: $orderId,
                    amountMinor: $amountMinor,
                    currency: $currency,
                    status: $current->statusValue(),
                    processedAt: null,
                );
            },
        );
    }
}
