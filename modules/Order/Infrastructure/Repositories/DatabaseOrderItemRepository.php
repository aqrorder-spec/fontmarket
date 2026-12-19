<?php

declare(strict_types=1);

namespace Modules\Order\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Order\Domain\Contracts\OrderItemRepositoryInterface;
use Modules\Order\Domain\Entities\OrderItem;
use Modules\Order\Infrastructure\Models\OrderItemModel;

/**
 * CI4 implementation of the order-item repository (CHK-003). Insert-only
 * persistence: no update path, no soft deletes — snapshot rows are frozen
 * after insert.
 *
 * countsForOrderIds is ONE aggregate GROUP BY per page (batched read —
 * listing summaries never issue per-row queries).
 *
 * @covers PAY-001 CHK-003
 */
final class DatabaseOrderItemRepository implements OrderItemRepositoryInterface
{
    private const PROJECTION = 'id, order_id, product_id, product_slug, product_display_name, '
        . 'creator_id, creator_display_name, license_option_id, license_snapshot, asset_version_id, '
        . 'unit_price_minor, discount_minor, fee_minor, total_minor, quantity, created_at';

    public function __construct(
        private readonly OrderItemModel $model,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param list<OrderItem> $items
     */
    public function insertMany(int $orderId, array $items): void
    {
        $rows = [];

        foreach ($items as $item) {
            $row              = $item->toInsertRow();
            $row['order_id']   = $orderId;
            $row['created_at'] = $this->clock->nowString();

            $rows[] = $row;
        }

        if ($rows !== []) {
            $this->model->insertBatch($rows);
        }
    }

    /**
     * @return list<array<string, mixed>> raw rows (license_snapshot stays JSON text)
     */
    public function listForOrder(int $orderId): array
    {
        return $this->model->builder()
            ->select(self::PROJECTION)
            ->where('order_id', $orderId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
    }

    /**
     * @param list<int> $orderIds
     *
     * @return array<int, int> orderId => item count
     */
    public function countsForOrderIds(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = $this->model->builder()
            ->select('order_id, COUNT(*) AS item_count')
            ->whereIn('order_id', $orderIds)
            ->groupBy('order_id')
            ->get()
            ->getResultArray();

        // GROUP BY only yields groups WITH rows — requested ids that have no
        // item rows must still resolve (callers read per-order counts).
        $counts = array_fill_keys(array_map(intval(...), $orderIds), 0);

        foreach ($rows as $row) {
            $counts[(int) $row['order_id']] = (int) $row['item_count'];
        }

        return $counts;
    }
}
