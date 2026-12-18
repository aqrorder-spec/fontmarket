<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use DateTimeImmutable;
use Modules\Finance\Application\DTO\FinanceTotals;
use Modules\Finance\Application\DTO\LedgerTxnRow;

/**
 * Platform-wide finance overview read seam (FIN-003, admin surface). The
 * CALLER gates FINANCE_LEDGER_READ — the query itself is any-scope by
 * design (admin-only consumer).
 *
 * @covers FIN-003
 */
interface FinanceOverviewQueryInterface
{
    /**
     * Ledger transaction listing with optional filters (kind / order /
     * payout ref), newest first.
     *
     * @return PageResult<LedgerTxnRow>
     */
    public function listAll(PageRequest $page, ?string $kind = null, ?int $orderId = null, ?string $payoutRef = null): PageResult;

    /**
     * Per-currency category aggregates within a period
     * (gross/fee/refund/adjustment/payable/payout).
     *
     * @return list<FinanceTotals>
     */
    public function totalsByPeriod(DateTimeImmutable $periodStart, DateTimeImmutable $periodEnd): array;
}
