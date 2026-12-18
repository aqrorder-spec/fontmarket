<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Order payment failed event (PAY-007; PRD §8.4). Emitted by
 * MutateOrderStatus::markPaymentFailed when a failed attempt ends the
 * order's payment window. Payload carries the failure reason supplied by
 * the Payment module (operator-facing text; no provider secrets).
 *
 * Payload contract (schema v1):
 *   ['order_id' => int, 'buyer_id' => int, 'status' => 'payment_failed',
 *    'reason' => string]
 *
 * Cross-module consumers: Notification (buyer notice), Analytics.
 *
 * @covers PAY-007
 */
final class OrderPaymentFailed extends DomainEvent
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
        return 'order.payment_failed';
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
            'status'   => 'payment_failed',
            'reason'   => $this->reason,
        ];
    }
}
