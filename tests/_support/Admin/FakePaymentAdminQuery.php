<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Payment\Application\Contracts\PaymentAdminQueryInterface;

/**
 * Canned PaymentAdminQuery for the dashboard tile unit test — only
 * listAttempts() is consumed by DashboardController::assembleTiles()
 * (totals only); attemptsForOrder() returns an empty list (never called on
 * this path).
 */
final class FakePaymentAdminQuery implements PaymentAdminQueryInterface
{
    /** Payment attempts total surfaced on the dashboard tile. */
    public int $total = 9;

    /**
     * @return list<never>
     */
    public function attemptsForOrder(int $orderId): array
    {
        return [];
    }

    /**
     * @param array{status?: ?string, provider?: ?string, orderId?: ?int} $filters
     */
    public function listAttempts(array $filters, PageRequest $page): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, $this->total);
    }
}
