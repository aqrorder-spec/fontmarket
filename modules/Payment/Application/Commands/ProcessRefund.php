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
 *   3. bound the amount: 1..paid total AND cumulative — the sum of
 *      every non-rejected refund of this transaction plus the new
 *      amount may not exceed the paid total (over-refunds throw
 *      RefundNotPossible — audit PAY-002, wave 3);
 *   4. insert the refunds row (status 'requested', 'RF-'+OpaqueId) in
 *      its own three-valued-commit transaction with the
 *      'finance.refund_requested' audit row;
 *   5. call the provider OUTSIDE any DB transaction
 *      (gateway->refund on the original provider_txn_id);
 *   6. settle the refund row in a SECOND DB transaction:
 *        'processed' -> requested -> processed + processed_at +
 *          provider_refund_id + markRefundPartial/markRefundFull by
 *          amount vs paid total + finance.refund_processed outbox
 *          event + 'finance.refund_processed' audit row;
 *        'approved'  -> requested -> approved +
 *          finance.refund_approved event + audit row (the money
 *          movement closes later through a refund_processed webhook);
 *        anything else -> requested -> rejected (terminal, audited).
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

        // (2) Verified transaction precondition (PAY-007).
        $transaction = $this->transactions->findVerifiedForOrder($orderId);

        if ($transaction === null) {
            throw RefundNotPossible::forMissingTransaction($orderId);
        }

        // (3) Amount bounds + CUMULATIVE-refund bound (audit PAY-002,
        //     wave 3): every non-rejected refund of this transaction
        //     reserves the money; the new refund must fit in the REMAINING
        //     unrefunded slice of the paid total — two parallel partial
        //     refunds can never jointly exceed what was paid.
        $refundedMinor = $this->refunds->refundedTotalMinorFor((int) $transaction->id);

        if ($amountMinor <= 0 || $amountMinor > $paidTotalMinor) {
            throw RefundNotPossible::forAmount($amountMinor, $paidTotalMinor);
        }

        if ($amountMinor + $refundedMinor > $paidTotalMinor) {
            throw RefundNotPossible::forCumulativeOverRefund($amountMinor, $refundedMinor, $paidTotalMinor);
        }

        $reason = $reason === '' ? null : substr($reason, 0, 191);

        // (4) Refund row as a SEPARATE movement (own boundary); the
        // provider is the parent transaction's — the refund moves money
        // through the SAME provider the settlement used (PAY-002 wave 3:
        // the composite UNIQUE (provider, provider_refund_id) backs
        // provider-side refund idempotency).
        $refund = Refund::request(
            refundRef: 'RF-' . OpaqueId::generate(),
            paymentTransactionId: (int) $transaction->id,
            orderId: $orderId,
            amountMinor: $amountMinor,
            currency: $transaction->currency,
            provider: $transaction->provider,
            reason: $reason,
            actorId: $actorUserId,
        );

        $refundId = AtomicTransaction::run(
            'refunds#' . $refund->refundRef,
            function () use ($refund, $actorUserId, $orderId, $amountMinor, $transaction): int {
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
        try {
            $result = $this->gateway->refund(new RefundGatewayRequest(
                providerTxnId: (string) $transaction->providerTxnId,
                amountMinor: $amountMinor,
                currency: $transaction->currency,
                reason: $reason ?? 'refund',
            ));
        } catch (Throwable $failure) {
            // The request stands 'requested' for manual reconciliation;
            // the provider call failure is surfaced, nothing rolled back
            // that was not already committed deliberately.
            throw GatewayUnavailable::forFailure($this->gateway->provider(), $failure->getMessage());
        }

        // (6) Settlement in a SECOND transaction.
        return $this->settle($refundId, $refund, $orderId, $amountMinor, $paidTotalMinor, $transaction->currency, $result->refundId, $result->status);
    }

    /**
     * Settlement: refund status transition + order-side mutation +
     * outbox event + audit row, all inside ONE database transaction.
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
        $to = match ($gatewayStatus) {
            'processed' => RefundStatus::PROCESSED,
            'approved'  => RefundStatus::APPROVED,
            default     => RefundStatus::REJECTED,
        };

        TransitionGuard::assert(
            $refund->statusValue(),
            $to->value,
            RefundStatus::MAP,
            'refunds#' . (string) $refundId,
        );

        $processedAt = $to === RefundStatus::PROCESSED ? $this->clock->nowString() : null;

        return AtomicTransaction::run(
            'refunds#' . (string) $refundId,
            function () use ($refundId, $refund, $orderId, $amountMinor, $paidTotalMinor, $currency, $providerRefundId, $to, $processedAt): RefundView {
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
}
