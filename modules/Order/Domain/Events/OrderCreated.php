<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order placed event (PAY-001; PRD §8.4). Emitted by PlaceOrder when the
 * immutable snapshot is committed; appended to the outbox INSIDE the same
 * database transaction as the insert (invariant 15).
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'pending_payment',
 *    'currency' => string, 'total_minor' => int]
 *
 * Cross-module consumers: Payment (provider session opening), Notification
 * (buyer confirmation), Analytics (checkout funnel). Order itself only
 * emits — never subscribes (PRD §8.3).
 *
 * @covers PAY-001 CHK-004
 */
final class OrderCreated extends DomainEvent
{
    public function __construct(
        private readonly int $orderId,
        private readonly int $buyerId,
        private readonly string $currency,
        private readonly int $totalMinor,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'order.created';
    }

    public function aggregateId(): int
    {
        return $this->orderId;
    }

    /**
     * @return array{order_id: int, buyer_id: int, status: string, currency: string, total_minor: int}
     */
    public function payload(): array
    {
        return [
            'order_id'   => $this->orderId,
            'buyer_id'   => $this->buyerId,
            'status'     => 'pending_payment',
            'currency'   => $this->currency,
            'total_minor' => $this->totalMinor,
        ];
    }
}
