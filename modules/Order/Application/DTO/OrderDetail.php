<?php

declare(strict_types=1);

namespace Modules\Order\Application\DTO;

use DateTimeImmutable;

/**
 * Readonly buyer-facing order detail: header + frozen item snapshot rows
 * (CHK-003: the snapshot never changes after creation).
 *
 * @covers PAY-001 CHK-003 LIC-002 (read side)
 */
final class OrderDetail
{
    /**
     * @param list<array<string, mixed>> $items decoded order_items snapshot rows
     * @param list<array<string, mixed>> $statusHistory order_status_histories rows (from, to, reason, at)
     */
    public function __construct(
        public readonly int $id,
        public readonly string $orderNumber,
        public readonly int $buyerId,
        public readonly string $status,
        public readonly string $currency,
        public readonly int $subtotalMinor,
        public readonly int $discountMinor,
        public readonly int $feeMinor,
        public readonly int $taxMinor,
        public readonly int $totalMinor,
        public readonly ?DateTimeImmutable $placedAt,
        public readonly ?DateTimeImmutable $paidAt,
        public readonly array $items,
        public readonly array $statusHistory,
    ) {
    }

    /** @return array<string, mixed> ViewModel-safe payload */
    public function toArray(): array
    {
        return [
            'id'            => $this->id,
            'order_number'  => $this->orderNumber,
            'buyer_id'      => $this->buyerId,
            'status'        => $this->status,
            'currency'      => $this->currency,
            'subtotal_minor' => $this->subtotalMinor,
            'discount_minor' => $this->discountMinor,
            'fee_minor'     => $this->feeMinor,
            'tax_minor'     => $this->taxMinor,
            'total_minor'   => $this->totalMinor,
            'placed_at'     => $this->placedAt?->format('Y-m-d H:i:s'),
            'paid_at'       => $this->paidAt?->format('Y-m-d H:i:s'),
            'items'         => $this->items,
            'status_history' => $this->statusHistory,
        ];
    }
}
