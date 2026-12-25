<?php

declare(strict_types=1);

namespace Modules\Order\Application\DTO;

/**
 * Readonly committed order snapshot WITH items, consumed by License
 * (entitlement issuance), Finance (ledger construction), and Payment
 * (reconciliation) — REA-MAP §3 "OrderSnapshot for Finance".
 *
 * Fields deliberately raw-and-flat: cross-module consumers re-derive
 * their own domain objects; they never receive live Order entities.
 *
 * @covers PAY-001 PAY-006 LIC-003 FIN-001
 */
final class OrderWithItems
{
    /**
     * @param array<string, mixed>        $order order row projection (id, order_number, buyer_id,
     *                                             status, currency, subtotal/discount/fee/tax/total minor,
     *                                             idempotency_key, coupon_snapshot DECODED to an array
     *                                             (FIN-CP02/F01 — the Finance funding guards read it),
     *                                             placed/paid timestamps)
     * @param list<array<string, mixed>>   $items frozen item rows incl. product/creator identity,
     *                                             license_option_id, decoded license_snapshot,
     *                                             asset_version_id, price/total minor, quantity
     */
    public function __construct(
        public readonly int $id,
        public readonly string $orderNumber,
        public readonly array $order,
        public readonly array $items,
    ) {
    }

    /** @return array<string, mixed> payload shared across module boundaries */
    public function toArray(): array
    {
        return [
            'id'           => $this->id,
            'order_number' => $this->orderNumber,
            'order'        => $this->order,
            'items'        => $this->items,
        ];
    }
}
