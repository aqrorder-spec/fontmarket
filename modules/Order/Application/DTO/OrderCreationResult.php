<?php

declare(strict_types=1);

namespace Modules\Order\Application\DTO;

/**
 * Result of order placement (success OR idempotent replay of an identical
 * idempotency key — CHK-004: replay returns the original order, never a
 * second one).
 *
 * @covers PAY-001 CHK-004
 */
final class OrderCreationResult
{
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderNumber,
        public readonly string $status,
        public readonly bool $replayed,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'order_id'     => $this->orderId,
            'order_number' => $this->orderNumber,
            'status'       => $this->status,
            'replayed'     => $this->replayed,
        ];
    }
}
