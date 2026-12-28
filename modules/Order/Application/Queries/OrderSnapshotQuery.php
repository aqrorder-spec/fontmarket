<?php

declare(strict_types=1);

namespace Modules\Order\Application\Queries;

use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\DTO\OrderWithItems;
use Modules\Order\Domain\Contracts\OrderItemRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderRepositoryInterface;
use Modules\Order\Domain\Entities\Order;

/**
 * Committed-snapshot read for cross-module consumers (REA-MAP §3
 * "OrderSnapshot for Finance") — implements the frozen cross-module seam
 * OrderSnapshotQueryInterface.
 *
 * Consumers: License part 3 (entitlement issuance after order.paid,
 * LIC-003), Finance (ledger entry construction FIN-001/FIN-003),
 * Payment (reconciliation PAY-006). Read-only: mutations go through
 * OrderStatusMutationInterface, never this seam.
 *
 * Item rows carry the DECODED license_snapshot array (CHK-003: the frozen
 * terms as data, not JSON text). Fields deliberately raw-and-flat:
 * consumers re-derive their own domain objects.
 *
 * @covers PAY-001 PAY-006 LIC-003 FIN-001
 */
final class OrderSnapshotQuery implements OrderSnapshotQueryInterface
{
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderItemRepositoryInterface $items,
    ) {
    }

    /** Full snapshot by internal id; null when the order does not exist. */
    public function orderWithItems(int $orderId): ?OrderWithItems
    {
        $order = $this->orders->find($orderId);

        if ($order === null) {
            return null;
        }

        return $this->snapshotFor($order);
    }

    /** Full snapshot by public order number; null when it does not exist. */
    public function orderWithItemsByNumber(string $orderNumber): ?OrderWithItems
    {
        $order = $this->orders->findByNumber($orderNumber);

        if ($order === null) {
            return null;
        }

        return $this->snapshotFor($order);
    }

    // ------------------------------------------------------------------

    /**
     * Assemble the order projection (id, number, buyer, status, money
     * block, idempotency key, coupon snapshot DECODED, timestamps) plus
     * decoded item rows (FIN-CP02/F01: coupon_snapshot must reach the
     * Finance funding guards as an array, never as stored JSON text).
     */
    private function snapshotFor(Order $order): OrderWithItems
    {
        $rawItems = $this->items->listForOrder((int) $order->id);

        // PM2-REM-01 (lane-discovered, 2026-12-28): the previous union
        // shape `$row + ['license_snapshot' => decode(...)]` NEVER decoded
        // — the union keeps the left side's existing key, and the raw row
        // ALWAYS carries license_snapshot as JSON text (the projection
        // selects it), so every real consumer received the raw STRING and
        // LicenseSnapshot::fromOrderItem skipped every item as 'no LIC-002
        // basis' — the entire real issuance path (order.paid replay + the
        // manual spark retry) was a silent no-op (granted 0, no
        // entitlements, no markFulfilled). The unit lanes never saw it:
        // their fake snapshot query hands the decoded array directly. The
        // MySQL issuance concurrency lane surfaced it first-hand (run
        // 52345279409: both children clean with orderStatus 'paid',
        // itemCount 2, granted 0). The decoded array REPLACES the raw text
        // now — the FIN-CP02 coupon discipline this line always meant.
        $items = array_map(
            function (array $row): array {
                $row['license_snapshot'] = $this->decodeSnapshot($row['license_snapshot'] ?? null);

                return $row;
            },
            $rawItems,
        );

        return new OrderWithItems(
            (int) $order->id,
            $order->orderNumber,
            [
                'id'                         => (int) $order->id,
                'order_number'              => $order->orderNumber,
                'buyer_id'                   => $order->buyerId,
                'status'                     => $order->statusValue(),
                'currency'                   => $order->currency,
                'subtotal_minor'             => $order->subtotalMinor,
                'discount_minor'             => $order->discountMinor,
                'fee_minor'                  => $order->feeMinor,
                'tax_minor'                   => $order->taxMinor,
                'total_minor'                => $order->totalMinor,
                'idempotency_key'            => $order->idempotencyKey,
                'commission_config_snapshot' => $order->commissionConfigSnapshot,
                // FIN-CP02/F01 remediation: the stored coupon snapshot is
                // projected DECODED (the F-03 funding guards read this key
                // with an is_array() gate) — NULL/malformed degrade to []
                // exactly like the item license snapshots: the read path
                // never parse-fails.
                'coupon_snapshot'            => $this->decodeSnapshot($order->couponSnapshot),
                'placed_at'                  => $order->placedAt,
                'paid_at'                    => $order->paidAt,
            ],
            $items,
        );
    }

    /**
     * Decode the stored license snapshot JSON; malformed documents degrade
     * to an empty array (read path never parse-fails).
     *
     * @return array<string, mixed>
     */
    private function decodeSnapshot(mixed $json): array
    {
        if (! is_string($json) || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }
}
