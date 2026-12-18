<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Order\Application\Contracts\OrderQueryInterface;
use Modules\Order\Application\DTO\OrderDetail;

/**
 * Canned OrderQuery for the dashboard tile unit test — only listAll() is
 * consumed by DashboardController::assembleTiles() (totals only: the tile
 * reads ->total and counts the latest-page items, so no OrderSummary
 * values are canned). The buyer-scoped methods stay empty/null.
 */
final class FakeOrderQuery implements OrderQueryInterface
{
    /** Monitored-orders total surfaced on the dashboard tile. */
    public int $total = 57;

    public function listForBuyer(int $buyerId, PageRequest $page): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, 0);
    }

    public function findForBuyer(int $buyerId, int $orderId): ?OrderDetail
    {
        return null;
    }

    public function findForBuyerByNumber(int $buyerId, string $orderNumber): ?OrderDetail
    {
        return null;
    }

    /**
     * @param array{status?: string, buyerId?: int, q?: string} $filters
     */
    public function listAll(array $filters, PageRequest $page): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, $this->total);
    }
}
