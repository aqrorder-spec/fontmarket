<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order fulfilled event (PAY-001/LIC-003; PRD §8.4). Emitted by
 * MutateOrderStatus::markFulfilled — called by License part 3 after
 * entitlement issuance against the committed order snapshot.
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'fulfilled']
 *
 * Cross-module consumers: Notification (delivery notice), Analytics.
 *
 * @covers PAY-001 LIC-003
 */
final class OrderFulfilled extends DomainEvent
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
        return 'order.fulfilled';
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
            'status'   => 'fulfilled',
        ];
    }
}
