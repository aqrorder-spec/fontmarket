<?php

declare(strict_types=1);

namespace Modules\Order\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use DateTimeImmutable;
use Modules\Order\Application\Contracts\OrderStatusMutationInterface;
use Modules\Order\Domain\Contracts\OrderRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderStatusHistoryRepositoryInterface;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Entities\OrderStatusHistory;
use Modules\Order\Domain\Enums\OrderStatus;
use Modules\Order\Domain\Events\OrderCancelled;
use Modules\Order\Domain\Events\OrderCompleted;
use Modules\Order\Domain\Events\OrderDisputed;
use Modules\Order\Domain\Events\OrderExpired;
use Modules\Order\Domain\Events\OrderFulfilled;
use Modules\Order\Domain\Events\OrderPaid;
use Modules\Order\Domain\Events\OrderPartiallyRefunded;
use Modules\Order\Domain\Events\OrderPaymentFailed;
use Modules\Order\Domain\Events\OrderRefunded;
use Modules\Order\Domain\Exceptions\OrderNotFound;
use Common\Tx\AtomicTransaction;

/**
 * Order status machine use case (PAY-001/PAY-007/LIC-003; invariant 12) —
 * implements the frozen cross-module seam OrderStatusMutationInterface
 * FULLY.
 *
 * Every method: load the order (OrderNotFound), assert the edge through
 * TransitionGuard against OrderStatus::MAP, then in ONE three-valued-commit
 * database transaction (AtomicTransaction — audit TXN-001, wave 3): update
 * status (+ paid_at on markPaid), append the history row (from/to/actor/
 * reason/provider reference — no secrets), append the matching order.*
 * outbox event (invariant 15) and the audit record (invariant 13).
 *
 * Actor permission checks for the edges belong to the CALLING modules
 * (frozen-seam contract): Payment gates markPaid/markPaymentFailed/
 * markRefundPartial/Full/markDisputed; License part 3 gates markFulfilled; Checkout/
 * buyer self-cancel gates markCancelled; the scheduler owns markExpired;
 * Admin gates markCompleted. The state machine itself is guarded here.
 *
 * @covers PAY-001 PAY-007 LIC-003
 */
final class MutateOrderStatus implements OrderStatusMutationInterface
{
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderStatusHistoryRepositoryInterface $histories,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * pending_payment -> paid.
     *
     * @throws OrderNotFound            unknown order id
     * @throws InvalidTransitionException current status is not pending_payment
     */
    public function markPaid(int $orderId, string $providerReference, ?DateTimeImmutable $paidAt = null): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::PAID);

        $paidAtString = ($paidAt ?? $this->clock->now())->format('Y-m-d H:i:s');

        $this->transact(
            $order,
            OrderStatus::PAID,
            $paidAtString,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::PAID->value,
                null,
                null,
                $providerReference,
            ),
            new OrderPaid(
                $orderId,
                $order->buyerId,
                $order->currency,
                $order->totalMinor,
                $providerReference,
            ),
            'order.paid',
            ['to' => OrderStatus::PAID->value, 'provider_reference' => $providerReference],
        );
    }

    /**
     * pending_payment -> payment_failed (failed attempt ends the window).
     */
    public function markPaymentFailed(int $orderId, string $reason): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::PAYMENT_FAILED);

        $this->transact(
            $order,
            OrderStatus::PAYMENT_FAILED,
            null,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::PAYMENT_FAILED->value,
                null,
                $reason,
                null,
            ),
            new OrderPaymentFailed($orderId, $order->buyerId, $reason),
            'order.payment_failed',
            ['to' => OrderStatus::PAYMENT_FAILED->value, 'reason' => $reason],
        );
    }

    /**
     * pending_payment -> cancelled (buyer- or support-initiated).
     */
    public function markCancelled(int $orderId, ?int $actorId, string $reason): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::CANCELLED);

        $this->transact(
            $order,
            OrderStatus::CANCELLED,
            null,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::CANCELLED->value,
                $actorId,
                $reason,
                null,
            ),
            new OrderCancelled($orderId, $order->buyerId, $actorId, $reason),
            'order.cancelled',
            ['to' => OrderStatus::CANCELLED->value, 'actor_id' => $actorId, 'reason' => $reason],
        );
    }

    /**
     * pending_payment -> expired (scheduler-driven; idempotent — the guard
     * already rejects an expired order's second expiry).
     */
    public function markExpired(int $orderId): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::EXPIRED);

        $this->transact(
            $order,
            OrderStatus::EXPIRED,
            null,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::EXPIRED->value,
                null,
                null,
                null,
            ),
            new OrderExpired($orderId, $order->buyerId),
            'order.expired',
            ['to' => OrderStatus::EXPIRED->value],
        );
    }

    /**
     * paid -> partially_refunded (refund flow stays open).
     */
    public function markRefundPartial(int $orderId, string $reason): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::PARTIALLY_REFUNDED);

        $this->transact(
            $order,
            OrderStatus::PARTIALLY_REFUNDED,
            null,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::PARTIALLY_REFUNDED->value,
                null,
                $reason,
                null,
            ),
            new OrderPartiallyRefunded($orderId, $order->buyerId, $reason),
            'order.partially_refunded',
            ['to' => OrderStatus::PARTIALLY_REFUNDED->value, 'reason' => $reason],
        );
    }

    /**
     * paid | partially_refunded -> refunded (terminal refund state).
     */
    public function markRefundFull(int $orderId, string $reason): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::REFUNDED);

        $this->transact(
            $order,
            OrderStatus::REFUNDED,
            null,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::REFUNDED->value,
                null,
                $reason,
                null,
            ),
            new OrderRefunded($orderId, $order->buyerId, $reason),
            'order.refunded',
            ['to' => OrderStatus::REFUNDED->value, 'reason' => $reason],
        );
    }

    /**
     * paid -> disputed (chargeback; provider-dependent).
     */
    public function markDisputed(int $orderId, string $reason): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::DISPUTED);

        $this->transact(
            $order,
            OrderStatus::DISPUTED,
            null,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::DISPUTED->value,
                null,
                $reason,
                null,
            ),
            new OrderDisputed($orderId, $order->buyerId, $reason),
            'order.disputed',
            ['to' => OrderStatus::DISPUTED->value, 'reason' => $reason],
        );
    }

    /**
     * paid -> fulfilled (entitlements issued; License part 3 calls this).
     */
    public function markFulfilled(int $orderId): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::FULFILLED);

        $this->transact(
            $order,
            OrderStatus::FULFILLED,
            null,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::FULFILLED->value,
                null,
                null,
                null,
            ),
            new OrderFulfilled($orderId, $order->buyerId),
            'order.fulfilled',
            ['to' => OrderStatus::FULFILLED->value],
        );
    }

    /**
     * fulfilled -> completed (terminal; manual/admin or policy-driven).
     */
    public function markCompleted(int $orderId): void
    {
        $order = $this->load($orderId);

        $this->assertTransition($order, OrderStatus::COMPLETED);

        $this->transact(
            $order,
            OrderStatus::COMPLETED,
            null,
            OrderStatusHistory::transition(
                $orderId,
                $order->statusValue(),
                OrderStatus::COMPLETED->value,
                null,
                null,
                null,
            ),
            new OrderCompleted($orderId, $order->buyerId),
            'order.completed',
            ['to' => OrderStatus::COMPLETED->value],
        );
    }

    // ------------------------------------------------------------------
    // Shared plumbing
    // ------------------------------------------------------------------

    /** @throws OrderNotFound */
    private function load(int $orderId): Order
    {
        $order = $this->orders->find($orderId);

        if ($order === null) {
            throw OrderNotFound::forId($orderId);
        }

        return $order;
    }

    /**
     * @throws InvalidTransitionException illegal edge for the current status
     */
    private function assertTransition(Order $order, OrderStatus $to): void
    {
        TransitionGuard::assert(
            $order->statusValue(),
            $to->value,
            OrderStatus::MAP,
            'orders#' . (string) $order->id,
        );
    }

    /**
     * ONE three-valued-commit transaction for the whole move: status
     * update (+ paid_at), history append, outbox event, audit row
     * (invariants 12/13/15).
     *
     * @param array<string, mixed> $auditContext
     */
    private function transact(
        Order $order,
        OrderStatus $to,
        ?string $paidAt,
        OrderStatusHistory $history,
        DomainEvent $event,
        string $auditAction,
        array $auditContext,
    ): void {
        AtomicTransaction::run(
            'orders#' . (string) $order->id,
            function () use ($order, $to, $paidAt, $history, $event, $auditAction, $auditContext): void {
                // ONLY status (+ paid_at on markPaid) mutates — the money and
                // identity columns of the committed snapshot are frozen
                // (CHK-003). ORD-001 (wave 3): the conditional transition —
                // an order raced past the expected state by a concurrent
                // writer moves NOTHING and surfaces the typed failure.
                $moved = $this->orders->updateStatus((int) $order->id, OrderStatus::from($order->statusValue()), $to, $paidAt);

                if (! $moved) {
                    throw new InvalidTransitionException(
                        $order->statusValue(),
                        $to->value,
                        'orders#' . (string) $order->id,
                        'the order raced past the expected state (conditional update moved 0 rows)',
                    );
                }

                $this->histories->append($history);

                $this->outbox->append($event);

                $this->audit->record(
                    $auditAction,
                    'order',
                    $order->id,
                    $auditContext + ['from' => $order->statusValue()],
                );
            },
        );
    }
}
