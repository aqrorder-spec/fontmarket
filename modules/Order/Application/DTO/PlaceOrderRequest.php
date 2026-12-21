<?php

declare(strict_types=1);

namespace Modules\Order\Application\DTO;

/**
 * Order placement command payload (PAY-001; invariant 3/4: totals are
 * server-computed by the Checkout module and re-validated by the Order
 * domain before persistence — a tampered payload is rejected, never
 * trusted).
 *
 * @covers PAY-001 CHK-002 CHK-003 CHK-004
 */
final class PlaceOrderRequest
{
    /**
     * @param int                       $buyerId         buyer user id (server session, never client input)
     * @param non-empty-string          $idempotencyKey  checkout-initiation idempotency key (UNIQUE)
     * @param string                    $currency        ISO-4217, applies to every amount
     * @param int                       $subtotalMinor   sum(item unit_price * quantity)
     * @param int                       $discountMinor   order-level discount share
     * @param int                       $feeMinor        order-level platform fee share (commission snapshot basis)
     * @param int                       $taxMinor        order-level tax share (TBD policy, default 0)
     * @param int                       $totalMinor      subtotal - discount + fee + tax
     * @param list<PlaceOrderItemRequest> $items         immutable item snapshots
     * @param array<string, mixed>|null  $couponSnapshot promo rules snapshot at placement
     *                                                    (PRD §6.10: stored in the order
     *                                                    snapshot; null = no coupon applied)
     */
    public function __construct(
        public readonly int $buyerId,
        public readonly string $idempotencyKey,
        public readonly string $currency,
        public readonly int $subtotalMinor,
        public readonly int $discountMinor,
        public readonly int $feeMinor,
        public readonly int $taxMinor,
        public readonly int $totalMinor,
        public readonly array $items,
        public readonly ?array $couponSnapshot = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'buyer_id'       => $this->buyerId,
            'idempotency_key' => $this->idempotencyKey,
            'currency'       => $this->currency,
            'subtotal_minor' => $this->subtotalMinor,
            'discount_minor' => $this->discountMinor,
            'fee_minor'      => $this->feeMinor,
            'tax_minor'      => $this->taxMinor,
            'total_minor'    => $this->totalMinor,
            'coupon_snapshot' => $this->couponSnapshot,
            'items'          => array_map(
                static fn (PlaceOrderItemRequest $item): array => $item->toArray(),
                $this->items,
            ),
        ];
    }
}
