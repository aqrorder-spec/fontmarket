<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Contracts;

use Modules\Order\Domain\Entities\OrderStatusHistory;

/**
 * Order status history persistence contract (PAY-001; invariant 12).
 *
 * Append-only: every state-machine move lands as one row with from/to,
 * optional actor/reason and the provider reference context for markPaid
 * (no secrets — PRD §14.1 L6). No update path, no soft deletes.
 *
 * Implementations: Modules\Order\Infrastructure\Repositories\DatabaseOrderStatusHistoryRepository
 * (test lane: Tests\Support\Order\InMemoryOrderRepository).
 *
 * @covers PAY-001 CHK-003
 */
interface OrderStatusHistoryRepositoryInterface
{
    /** Append one transition row (created_at stamped inside the caller's transaction). */
    public function append(OrderStatusHistory $history): void;

    /**
     * Transition trace for one order, newest first (status timeline view).
     *
     * @return list<array<string, mixed>> rows ordered by created_at DESC, id DESC
     */
    public function listForOrder(int $orderId): array;
}
