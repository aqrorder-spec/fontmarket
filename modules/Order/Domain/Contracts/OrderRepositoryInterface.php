<?php

declare(strict_types=1);

namespace Modules\Order\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Order\Domain\Entities\Order;
use Modules\Order\Domain\Entities\OrderItem;
use Modules\Order\Domain\Enums\OrderStatus;

/**
 * Order aggregate persistence contract (PAY-001; CHK-003/CHK-004).
 *
 * Write discipline (CHK-003: immutable snapshot):
 *   - insert() writes the order row AND its item rows in ONE database
 *     transaction — an order never exists without its full snapshot;
 *   - updateStatus() is the ONLY mutation path after insert and touches
 *     exactly the status (+ paid_at on markPaid) columns. Money and
 *     identity columns have no update path at all.
 *
 * Read discipline: explicit projections, deterministic order
 * (newest-first with id tie-breaker, REA-MAP §10).
 *
 * Implementations: Modules\Order\Infrastructure\Repositories\DatabaseOrderRepository
 * (test lane: Tests\Support\Order\InMemoryOrderRepository).
 *
 * @covers PAY-001 CHK-003 CHK-004
 */
interface OrderRepositoryInterface
{
    /** Find one order by primary key (any status). */
    public function find(int $orderId): ?Order;

    /** Find one order by its public "FM-..." number (any status). */
    public function findByNumber(string $orderNumber): ?Order;

    /** Buyer-scoped lookup by public order number (IDOR anchor: null when not owned). */
    public function findByNumberAndBuyer(string $orderNumber, int $buyerId): ?Order;

    /** Idempotency lookup (CHK-004: replay detection before any insert). */
    public function findByIdempotencyKey(string $idempotencyKey): ?Order;

    /**
     * Insert order + items atomically; returns the new order id.
     *
     * @param list<OrderItem> $items the frozen snapshot lines (order_id is assigned here)
     */
    public function insert(Order $order, array $items): int;

    /**
     * The ONLY post-insert mutation: status (+ paid_at when the target is
     * paid) — a CONDITIONAL transition (audit ORD-001, wave 3): the write
     * carries the expected source status and succeeds only while the row
     * still holds it (compare-and-set; zero affected rows -> false, the
     * order raced past the expected state and the caller surfaces the
     * typed transition failure). Money/identity columns are untouched
     * forever (CHK-003).
     *
     * @return bool true when the row moved under this call's expected state
     */
    public function updateStatus(int $orderId, OrderStatus $expectedFrom, OrderStatus $to, ?string $paidAt = null): bool;

    /**
     * Buyer-scoped listing, newest first (id DESC tie-breaker).
     *
     * @return PageResult<array<string, mixed>> order rows without item counts (counts are a separate batched read)
     */
    public function listForBuyer(int $buyerId, PageRequest $page): PageResult;

    /**
     * Operational listing (admin/finance monitor): status/buyer filters,
     * q = order-number prefix, bounded pagination, sort allowlist
     * [status, buyer, newest].
     *
     * @param array{status?: string, buyerId?: int, q?: string} $filters
     *
     * @return PageResult<array<string, mixed>>
     */
    public function listAll(array $filters, PageRequest $page): PageResult;

    /**
     * Expiry scheduler source: pending_payment orders placed before the
     * cutoff ("YYYY-MM-DD HH:MM:SS").
     *
     * @return list<Order>
     */
    public function listPendingPaymentOlderThan(string $cutoffDatetime): array;

    /** Row count for one status value (monitoring/statistics; minimal). */
    public function countByStatus(string $status): int;
}
