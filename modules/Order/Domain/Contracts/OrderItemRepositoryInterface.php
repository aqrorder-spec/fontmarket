<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Contracts;

use Modules\Order\Domain\Entities\OrderItem;

/**
 * Order-item persistence contract (PAY-001/CHK-003).
 *
 * Item rows are immutable after insert: there is no update path and no
 * soft delete. listForOrder returns raw rows (license_snapshot stays the
 * stored JSON string; decoding happens in the read-side query services).
 *
 * Implementations: Modules\Order\Infrastructure\Repositories\DatabaseOrderItemRepository
 * (test lane: Tests\Support\Order\InMemoryOrderRepository).
 *
 * @covers PAY-001 CHK-003
 */
interface OrderItemRepositoryInterface
{
    /**
     * Insert the item lines of one order (placement transaction).
     *
     * @param list<OrderItem> $items
     */
    public function insertMany(int $orderId, array $items): void;

    /**
     * Full item projection for one order (insert order preserved).
     *
     * @return list<array<string, mixed>> raw rows incl. license_snapshot JSON string
     */
    public function listForOrder(int $orderId): array;

    /**
     * Batched item counts for listing summaries — ONE aggregate query per
     * page, never per row (no N+1; PRD §27.2 rule 3).
     *
     * @param list<int> $orderIds
     *
     * @return array<int, int> orderId => item count (missing ids map to nothing)
     */
    public function countsForOrderIds(array $orderIds): array;
}
