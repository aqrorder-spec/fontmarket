<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use DateTimeImmutable;
use Modules\Finance\Application\Contracts\FinanceOverviewQueryInterface;
use Modules\Finance\Application\DTO\FinanceTotals;

/**
 * Canned FinanceOverviewQuery for the dashboard tile unit test — only
 * totalsByPeriod() is consumed by DashboardController::assembleTiles();
 * listAll() returns an empty page (never called on this path).
 */
final class FakeFinanceOverview implements FinanceOverviewQueryInterface
{
    /** @var list<FinanceTotals> */
    public array $totals = [];

    public function __construct()
    {
        $this->totals = [
            // currency, gross, fee, refund, adjustment, payable, payout (minor)
            new FinanceTotals('USD', 125_000, 18_750, 5_000, 2_000, 99_250, 40_000),
        ];
    }

    public function listAll(PageRequest $page, ?string $kind = null, ?int $orderId = null, ?string $payoutRef = null): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, 0);
    }

    public function totalsByPeriod(DateTimeImmutable $periodStart, DateTimeImmutable $periodEnd): array
    {
        return $this->totals;
    }
}
