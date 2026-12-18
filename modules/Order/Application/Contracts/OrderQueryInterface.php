<?php

declare(strict_types=1);

namespace Modules\Order\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Order\Application\DTO\OrderDetail;
use Modules\Order\Application\DTO\OrderSummary;

/**
 * Cross-module read contract over the order aggregate (REA-MAP §3
 * "OrderQuery, buyer-owned"). Consumers: the buyer account pages (self
 * scope), the Admin module order monitor (any scope), and Payment
 * reconciliation lookups.
 *
 * Scope discipline (PRD §8.3): this seam returns DATA ONLY. Callers own
 * the authorization decision:
 *   - self scope (buyer account) requires ORDERS_SELF_READ and must pass
 *     the buyer's own user id — never trust a client-supplied buyer id;
 *   - any scope (admin/finance monitoring) requires ORDERS_ANY_READ at
 *     the calling module's use-case boundary.
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers PAY-001 (order read side)
 */
interface OrderQueryInterface
{
    /**
     * Buyer-scoped listing (orders index). Deterministic order:
     * newest first (id DESC tie-breaker; REA-MAP §10).
     *
     * @return PageResult<OrderSummary>
     */
    public function listForBuyer(int $buyerId, PageRequest $page): PageResult;

    /** Buyer-scoped lookup by internal id; null when not found or not owned. */
    public function findForBuyer(int $buyerId, int $orderId): ?OrderDetail;

    /** Buyer-scoped lookup by public order number; null when not found or not owned. */
    public function findForBuyerByNumber(int $buyerId, string $orderNumber): ?OrderDetail;

    /**
     * Any-scope listing for operational monitoring (status/buyer filters,
     * bounded pagination, sort allowlist: status, buyer, newest).
     *
     * @param array{status?: string, buyerId?: int, q?: string} $filters
     *
     * @return PageResult<OrderSummary>
     */
    public function listAll(array $filters, PageRequest $page): PageResult;
}
