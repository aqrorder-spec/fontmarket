<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order disputed event (PAY-007; PRD §8.4). Emitted by
 * MutateOrderStatus::markDisputed when a chargeback is opened
 * (provider-dependent). Resolution policy lives with Payment/Finance
 * (PRD-silent on the resolution edges — the state machine makes
 * disputed terminal in this branch).
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'disputed',
 *    'reason' => string]
 *
 * @covers PAY-007
 */
final class OrderDisputed extends DomainEvent
{
    public function __construct(
        private readonly int $orderId,
        private readonly int $buyerId,
        private readonly string $reason,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'order.disputed';
    }

    public function aggregateId(): int
    {
        return $this->orderId;
    }

    /**
     * @return array{order_id: int, buyer_id: int, status: string, reason: string}
     */
    public function payload(): array
    {
        return [
            'order_id' => $this->orderId,
            'buyer_id' => $this->buyerId,
            'status'   => 'disputed',
            'reason'   => $this->reason,
        ];
    }
}
