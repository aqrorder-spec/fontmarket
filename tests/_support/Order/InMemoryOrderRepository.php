<?php

declare(strict_types=1);

namespace Tests\Support\Order;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Order\Domain\Contracts\OrderItemRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderStatusHistoryRepositoryInterface;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Entities\OrderItem;
use Modules\Order\Domain\Entities\OrderStatusHistory;
use Modules\Order\Domain\Enums\OrderStatus;

/**
 * In-memory persistence fake for the Order module unit lane (WAV-01:
 * authored, never executed). Implements the full repository surface for
 * orders, items and status histories over three in-memory arrays, so
 * PlaceOrder / MutateOrderStatus / queries can run without a database.
 *
 * Semantics mirrored from the Database implementations:
 *   - insert(): order + items atomically (trivially atomic in memory);
 *   - updateStatus(): the ONLY post-insert mutation;
 *   - listings: newest first (id DESC);
 *   - countsForOrderIds(): one aggregate pass, no per-row lookups.
 */
final class InMemoryOrderRepository implements
    OrderRepositoryInterface,
    OrderItemRepositoryInterface,
    OrderStatusHistoryRepositoryInterface
{
    /** @var array<int, array<string, mixed>> order rows */
    public array $orders = [];

    /** @var array<int, list<array<string, mixed>>> order_id => item rows */
    public array $items = [];

    /** @var array<int, list<array<string, mixed>>> order_id => history rows */
    public array $histories = [];

    private int $nextOrderId = 1;

    private int $nextItemId = 1;

    private int $nextHistoryId = 1;

    // ------------------------------------------------------------------
    // OrderRepositoryInterface
    // ------------------------------------------------------------------

    public function find(int $orderId): ?Order
    {
        return isset($this->orders[$orderId]) ? Order::fromRow($this->orders[$orderId]) : null;
    }

    public function findByNumber(string $orderNumber): ?Order
    {
        foreach ($this->orders as $row) {
            if ($row['order_number'] === $orderNumber) {
                return Order::fromRow($row);
            }
        }

        return null;
    }

    public function findByNumberAndBuyer(string $orderNumber, int $buyerId): ?Order
    {
        foreach ($this->orders as $row) {
            if ($row['order_number'] === $orderNumber && $row['buyer_id'] === $buyerId) {
                return Order::fromRow($row);
            }
        }

        return null;
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?Order
    {
        foreach ($this->orders as $row) {
            if ($row['idempotency_key'] === $idempotencyKey) {
                return Order::fromRow($row);
            }
        }

        return null;
    }

    /**
     * @param list<OrderItem> $items
     */
    public function insert(Order $order, array $items): int
    {
        $orderId = $this->nextOrderId++;

        $row            = $order->toInsertRow();
        $row['id']      = $orderId;
        $row['placed_at'] ??= date('Y-m-d H:i:s');
        $row['created_at'] = date('Y-m-d H:i:s');
        $row['updated_at'] = date('Y-m-d H:i:s');

        $this->orders[$orderId] = $row;

        foreach ($items as $item) {
            $itemRow            = $item->toInsertRow();
            $itemRow['id']      = $this->nextItemId++;
            $itemRow['order_id'] = $orderId;
            $itemRow['created_at'] = date('Y-m-d H:i:s');

            $this->items[$orderId][] = $itemRow;
        }

        return $orderId;
    }

    public function updateStatus(int $orderId, OrderStatus $to, ?string $paidAt = null): void
    {
        if (! isset($this->orders[$orderId])) {
            return;
        }

        $this->orders[$orderId]['status'] = $to->value;

        if ($paidAt !== null) {
            $this->orders[$orderId]['paid_at'] = $paidAt;
        }

        $this->orders[$orderId]['updated_at'] = date('Y-m-d H:i:s');
    }

    public function listForBuyer(int $buyerId, PageRequest $page): PageResult
    {
        $rows = array_values(array_filter(
            $this->orders,
            static fn (array $row): bool => $row['buyer_id'] === $buyerId,
        ));

        return $this->paginate($rows, $page);
    }

    /**
     * @param array{status?: string, buyerId?: int, q?: string} $filters
     */
    public function listAll(array $filters, PageRequest $page): PageResult
    {
        $rows = array_values(array_filter(
            $this->orders,
            static fn (array $row): bool => (! isset($filters['status']) || $filters['status'] === null || $filters['status'] === '' || $row['status'] === $filters['status'])
                && (! isset($filters['buyerId']) || $filters['buyerId'] === null || $filters['buyerId'] === 0 || $row['buyer_id'] === $filters['buyerId'])
                && (! isset($filters['q']) || $filters['q'] === null || $filters['q'] === '' || str_starts_with((string) $row['order_number'], (string) $filters['q'])),
        ));

        return $this->paginate($rows, $page);
    }

    /**
     * @return list<Order>
     */
    public function listPendingPaymentOlderThan(string $cutoffDatetime): array
    {
        $rows = array_values(array_filter(
            $this->orders,
            static fn (array $row): bool => $row['status'] === OrderStatus::PENDING_PAYMENT->value
                && ($row['placed_at'] ?? '') !== ''
                && $row['placed_at'] < $cutoffDatetime,
        ));

        usort($rows, static fn (array $a, array $b): int => $a['placed_at'] <=> $b['placed_at']);

        return array_map(static fn (array $row): Order => Order::fromRow($row), $rows);
    }

    public function countByStatus(string $status): int
    {
        return count(array_filter(
            $this->orders,
            static fn (array $row): bool => $row['status'] === $status,
        ));
    }

    // ------------------------------------------------------------------
    // OrderItemRepositoryInterface
    // ------------------------------------------------------------------

    /**
     * @param list<OrderItem> $items
     */
    public function insertMany(int $orderId, array $items): void
    {
        foreach ($items as $item) {
            $itemRow            = $item->toInsertRow();
            $itemRow['id']      = $this->nextItemId++;
            $itemRow['order_id'] = $orderId;
            $itemRow['created_at'] = date('Y-m-d H:i:s');

            $this->items[$orderId][] = $itemRow;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForOrder(int $orderId): array
    {
        return $this->items[$orderId] ?? [];
    }

    /**
     * @param list<int> $orderIds
     *
     * @return array<int, int>
     */
    public function countsForOrderIds(array $orderIds): array
    {
        $counts = [];

        foreach ($orderIds as $orderId) {
            $counts[$orderId] = count($this->items[$orderId] ?? []);
        }

        return $counts;
    }

    // ------------------------------------------------------------------
    // OrderStatusHistoryRepositoryInterface
    // ------------------------------------------------------------------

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

    // ------------------------------------------------------------------

    /**
     * Newest first + bounded page (id DESC proxy for placement time).
     *
     * @param list<array<string, mixed>> $rows
     */
    private function paginate(array $rows, PageRequest $page): PageResult
    {
        usort($rows, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);

        $total = count($rows);
        $slice = array_slice($rows, $page->offset(), $page->perPage);

        return new PageResult($slice, $page->page, $page->perPage, $total);
    }
}
