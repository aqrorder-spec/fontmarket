<?php

declare(strict_types=1);

namespace Modules\Order\Application\DTO;

use DateTimeImmutable;

/**
 * Readonly list-row summary of an order (orders index, admin monitor).
 *
 * @covers PAY-001
 */
final class OrderSummary
{
    public function __construct(
        public readonly int $id,
        public readonly string $orderNumber,
        public readonly int $buyerId,
        public readonly string $status,
        public readonly string $currency,
        public readonly int $totalMinor,
        public readonly int $itemCount,
        public readonly ?DateTimeImmutable $placedAt,
    ) {
    }

    /**
     * Row shape: orders projection joined with an item count.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (string) ($row['order_number'] ?? ''),
            (int) ($row['buyer_id'] ?? 0),
            (string) ($row['status'] ?? ''),
            (string) ($row['currency'] ?? ''),
            (int) ($row['total_minor'] ?? 0),
            (int) ($row['item_count'] ?? 0),
            isset($row['placed_at']) && $row['placed_at'] !== null
                ? new DateTimeImmutable((string) $row['placed_at'])
                : null,
        );
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'order_number' => $this->orderNumber,
            'buyer_id'     => $this->buyerId,
            'status'       => $this->status,
            'currency'     => $this->currency,
            'total_minor'  => $this->totalMinor,
            'item_count'   => $this->itemCount,
            'placed_at'    => $this->placedAt?->format('Y-m-d H:i:s'),
        ];
    }
}
