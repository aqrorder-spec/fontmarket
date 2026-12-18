<?php

declare(strict_types=1);

namespace Modules\Order\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use DateTimeImmutable;
use InvalidArgumentException;
use Modules\Order\Application\Contracts\OrderQueryInterface;
use Modules\Order\Application\DTO\OrderDetail;
use Modules\Order\Application\DTO\OrderSummary;
use Modules\Order\Domain\Contracts\OrderItemRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderRepositoryInterface;
use Modules\Order\Domain\Contracts\OrderStatusHistoryRepositoryInterface;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Enums\OrderStatus;

/**
 * Read side over the order aggregate (PAY-001; REA-MAP §3
 * "OrderQuery, buyer-owned") — implements the frozen cross-module seam
 * OrderQueryInterface.
 *
 * Scope discipline (frozen contract): this query returns DATA ONLY.
 * Callers own the authorization decision — self scope requires
 * ORDERS_SELF_READ and must pass the buyer's own user id (never trust a
 * client-supplied buyer id); any scope requires ORDERS_ANY_READ at the
 * calling module's use-case boundary.
 *
 * Batched reads: item counts for listings resolve through ONE aggregate
 * query per page (countsForOrderIds) — no per-row queries (no N+1).
 * license_snapshot JSON is decoded once per item row here so consumers
 * receive ready arrays (CHK-003 read side).
 *
 * @covers PAY-001 CHK-003
 */
final class OrderQuery implements OrderQueryInterface
{
    /** Detail read needs order header + items + history — one of each. */
    public function __construct(
        private readonly OrderRepositoryInterface $orders,
        private readonly OrderItemRepositoryInterface $items,
        private readonly OrderStatusHistoryRepositoryInterface $histories,
    ) {
    }

    /**
     * Buyer-scoped listing, newest first (id DESC tie-breaker).
     *
     * @return PageResult<OrderSummary>
     */
    public function listForBuyer(int $buyerId, PageRequest $page): PageResult
    {
        $result = $this->orders->listForBuyer($buyerId, $page);

        return new PageResult(
            $this->toSummaries($result->items),
            $result->page,
            $result->perPage,
            $result->total,
        );
    }

    /**
     * Buyer-scoped lookup by internal id; null when not found OR not
     * owned (IDOR-safe: the buyer check happens before any item read).
     */
    public function findForBuyer(int $buyerId, int $orderId): ?OrderDetail
    {
        $order = $this->orders->find($orderId);

        if ($order === null || $order->buyerId !== $buyerId) {
            return null;
        }

        return $this->detailFor($order);
    }

    /** Buyer-scoped lookup by public order number; null when not owned. */
    public function findForBuyerByNumber(int $buyerId, string $orderNumber): ?OrderDetail
    {
        $order = $this->orders->findByNumberAndBuyer($orderNumber, $buyerId);

        if ($order === null) {
            return null;
        }

        return $this->detailFor($order);
    }

    /**
     * Any-scope listing for operational monitoring. Filters:
     * status (OrderStatus value), buyerId, q (order-number prefix); sort
     * allowlist [status, buyer, newest] is enforced upstream via
     * PageRequest::fromQuery by the calling surface.
     *
     * @param array{status?: string, buyerId?: int, q?: string} $filters
     *
     * @return PageResult<OrderSummary>
     */
    public function listAll(array $filters, PageRequest $page): PageResult
    {
        if (isset($filters['status']) && $filters['status'] !== null && $filters['status'] !== '') {
            $status = (string) $filters['status'];

            if (! in_array($status, OrderStatus::caseValues(), true)) {
                throw new InvalidArgumentException(sprintf('Unknown order status filter "%s".', $status));
            }
        }

        $result = $this->orders->listAll(
            [
                'status'  => isset($filters['status']) ? (string) $filters['status'] : null,
                'buyerId' => isset($filters['buyerId']) ? (int) $filters['buyerId'] : null,
                'q'       => isset($filters['q']) ? (string) $filters['q'] : null,
            ],
            $page,
        );

        return new PageResult(
            $this->toSummaries($result->items),
            $result->page,
            $result->perPage,
            $result->total,
        );
    }

    // ------------------------------------------------------------------
    // Mapping helpers
    // ------------------------------------------------------------------

    /**
     * Attach batched item counts to raw order rows.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<OrderSummary>
     */
    private function toSummaries(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $orderIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $counts   = $this->items->countsForOrderIds($orderIds);

        return array_map(
            static fn (array $row): OrderSummary => OrderSummary::fromRow(
                $row + ['item_count' => $counts[(int) $row['id']] ?? 0],
            ),
            $rows,
        );
    }

    /**
     * Build the full buyer-facing detail: frozen header + decoded item
     * snapshot rows + the status timeline.
     */
    private function detailFor(Order $order): OrderDetail
    {
        $items = array_map(
            fn (array $row): array => $row + [
                'license_snapshot' => $this->decodeSnapshot($row['license_snapshot'] ?? null),
            ],
            $this->items->listForOrder((int) $order->id),
        );

        return new OrderDetail(
            (int) $order->id,
            $order->orderNumber,
            $order->buyerId,
            $order->statusValue(),
            $order->currency,
            $order->subtotalMinor,
            $order->discountMinor,
            $order->feeMinor,
            $order->taxMinor,
            $order->totalMinor,
            $order->placedAt !== null ? new DateTimeImmutable($order->placedAt) : null,
            $order->paidAt !== null ? new DateTimeImmutable($order->paidAt) : null,
            $items,
            $this->histories->listForOrder((int) $order->id),
        );
    }

    /**
     * Decode the stored license snapshot JSON; a malformed document
     * degrades to an empty array (the snapshot is display data — never
     * a parse failure on the read path).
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
