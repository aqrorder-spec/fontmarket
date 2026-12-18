<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\DTO\OrderWithItems;

/**
 * Test double for the FROZEN Order module read seam
 * (OrderSnapshotQueryInterface): canned order snapshots with
 * configurable status/totals so Payment initiation/webhook tests can
 * drive the amount-mismatch and non-payable-state paths without the
 * Order module's own repositories (same-wave sibling).
 */
final class FakeOrderSnapshotQuery implements OrderSnapshotQueryInterface
{
    /** @var array<int, OrderWithItems> orderId => snapshot */
    private array $byOrderId = [];

    /** @var array<string, OrderWithItems> orderNumber => snapshot */
    private array $byOrderNumber = [];

    /**
     * @param list<array<string, mixed>> $items frozen item rows
     */
    public function add(
        int $orderId,
        string $orderNumber,
        string $status = 'pending_payment',
        int $buyerId = 7,
        string $currency = 'USD',
        int $totalMinor = 4500,
        array $items = [],
    ): void {
        $snapshot = new OrderWithItems(
            $orderId,
            $orderNumber,
            [
                'id'             => $orderId,
                'order_number'   => $orderNumber,
                'buyer_id'       => $buyerId,
                'status'         => $status,
                'currency'       => $currency,
                'subtotal_minor' => $totalMinor,
                'discount_minor' => 0,
                'fee_minor'      => 0,
                'tax_minor'      => 0,
                'total_minor'    => $totalMinor,
                'idempotency_key' => 'pay-test-' . $orderId,
                'placed_at'      => '2026-12-18 12:00:00',
                'paid_at'        => $status === 'paid' ? '2026-12-18 12:05:00' : null,
            ],
            $items,
        );

        $this->byOrderId[$orderId]         = $snapshot;
        $this->byOrderNumber[$orderNumber] = $snapshot;
    }

    public function orderWithItems(int $orderId): ?OrderWithItems
    {
        return $this->byOrderId[$orderId] ?? null;
    }

    public function orderWithItemsByNumber(string $orderNumber): ?OrderWithItems
    {
        return $this->byOrderNumber[$orderNumber] ?? null;
    }
}
