<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order partially refunded event (PAY-007; PRD §8.4). Emitted by
 * MutateOrderStatus::markRefundPartial — paid -> partially_refunded; the
 * refund flow remains open (a later full refund moves to refunded). Refund
 * amount bookkeeping lives in the Finance module (FIN-002).
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'partially_refunded',
 *    'reason' => string]
 *
 * @covers PAY-007
 */
final class OrderPartiallyRefunded extends DomainEvent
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
        return 'order.partially_refunded';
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
            'status'   => 'partially_refunded',
            'reason'   => $this->reason,
        ];
    }
}
