<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order cancelled event (PAY-001; PRD §8.4). Emitted by
 * MutateOrderStatus::markCancelled for buyer- or support-initiated
 * cancellation of a pending_payment order. Actor permission for the cancel
 * edge is checked by the CALLING module (Checkout/buyer self-cancel,
 * support flows) — the event only records what happened.
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'cancelled',
 *    'actor_id' => int|null, 'reason' => string]
 *
 * @covers PAY-001
 */
final class OrderCancelled extends DomainEvent
{
    public function __construct(
        private readonly int $orderId,
        private readonly int $buyerId,
        private readonly ?int $actorId,
        private readonly string $reason,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'order.cancelled';
    }

    public function aggregateId(): int
    {
        return $this->orderId;
    }

    /**
     * @return array{order_id: int, buyer_id: int, status: string, actor_id: int|null, reason: string}
     */
    public function payload(): array
    {
        return [
            'order_id' => $this->orderId,
            'buyer_id' => $this->buyerId,
            'status'   => 'cancelled',
            'actor_id' => $this->actorId,
            'reason'   => $this->reason,
        ];
    }
}
