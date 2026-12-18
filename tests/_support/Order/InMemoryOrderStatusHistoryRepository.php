<?php

declare(strict_types=1);

namespace Tests\Support\Order;

use Modules\Order\Domain\Contracts\OrderStatusHistoryRepositoryInterface;
use Modules\Order\Domain\Entities\OrderStatusHistory;

/**
 * In-memory persistence fake for the Order status-history seam (split out
 * of InMemoryOrderRepository: OrderItemRepositoryInterface and
 * OrderStatusHistoryRepositoryInterface BOTH declare listForOrder(int): array,
 * and a single PHP class cannot implement both colliding methods).
 *
 * Semantics mirrored from the Database implementation: newest first
 * (created_at DESC), rows shaped like DatabaseOrderRepositoryTest expects.
 */
final class InMemoryOrderStatusHistoryRepository implements OrderStatusHistoryRepositoryInterface
{
    /** @var array<int, list<array<string, mixed>>> order_id => history rows */
    public array $histories = [];

    private int $nextHistoryId = 1;

    public function append(OrderStatusHistory $history): void
    {
        $row            = $history->toInsertRow();
        $row['id']      = $this->nextHistoryId++;
        $row['order_id'] = $history->orderId;
        $row['created_at'] = date('Y-m-d H:i:s');

        $this->histories[$history->orderId][] = $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForOrder(int $orderId): array
    {
        $rows = $this->histories[$orderId] ?? [];

        usort($rows, static fn (array $a, array $b): int => $b['created_at'] <=> $a['created_at']);

        return $rows;
    }
}
