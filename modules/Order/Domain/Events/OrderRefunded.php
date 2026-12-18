<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order refunded (full) event (PAY-007; PRD §8.4). Emitted by
 * MutateOrderStatus::markRefundFull — paid (or partially_refunded) ->
 * refunded, the terminal refund state. Refund amount bookkeeping lives in
 * the Finance module (FIN-002); this event only signals the aggregate
 * reached the terminal refund status.
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'refunded',
 *    'reason' => string]
 *
 * Cross-module consumers: Finance (ledger balancing), Notification,
 * License (entitlement revocation decision point).
 *
 * @covers PAY-007
 */
final class OrderRefunded extends DomainEvent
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
        return 'order.refunded';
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
            'status'   => 'refunded',
            'reason'   => $this->reason,
        ];
    }
}
