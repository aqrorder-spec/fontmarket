<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order expired event (PAY-001; PRD §8.4). Emitted by
 * MutateOrderStatus::markExpired — driven by the scheduler (ExpireOrders
 * command: order:expire) when the payment window elapses without provider
 * confirmation.
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'expired']
 *
 * Cross-module consumers: Notification (buyer notice), Analytics
 * (payment-window funnel).
 *
 * @covers PAY-001
 */
final class OrderExpired extends DomainEvent
{
    public function __construct(
        private readonly int $orderId,
        private readonly int $buyerId,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'order.expired';
    }

    public function aggregateId(): int
    {
        return $this->orderId;
    }

    /**
     * @return array{order_id: int, buyer_id: int, status: string}
     */
    public function payload(): array
    {
        return [
            'order_id' => $this->orderId,
            'buyer_id' => $this->buyerId,
            'status'   => 'expired',
        ];
    }
}
