<?php

declare(strict_types=1);

namespace Modules\Order\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Order\Domain\Contracts\OrderStatusHistoryRepositoryInterface;
use Modules\Order\Domain\Entities\OrderStatusHistory;
use Modules\Order\Infrastructure\Models\OrderStatusHistoryModel;

/**
 * CI4 implementation of the order status history repository (invariant
 * 12). Append-only: created_at is stamped from the Clock (child model has
 * useTimestamps=false); there is no update path and no soft delete.
 *
 * @covers PAY-001 CHK-003
 */
final class DatabaseOrderStatusHistoryRepository implements OrderStatusHistoryRepositoryInterface
{
    private const PROJECTION = 'id, order_id, from_status, to_status, actor_id, reason, provider_reference, created_at';

    public function __construct(
        private readonly OrderStatusHistoryModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function append(OrderStatusHistory $history): void
    {
        // History writes bypass model timestamps (useTimestamps = false).
        $this->model->insert($history->toInsertRow() + ['created_at' => $this->clock->nowString()]);
    }

    /**
     * @return list<array<string, mixed>> rows newest first (created_at DESC, id DESC)
     */
    public function listForOrder(int $orderId): array
    {
        return $this->model->builder()
            ->select(self::PROJECTION)
            ->where('order_id', $orderId)
            ->orderBy('created_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();
    }
}
