<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use DateTimeImmutable;
use Modules\Finance\Application\Contracts\FinanceOverviewQueryInterface;
use Modules\Finance\Application\DTO\FinanceTotals;
use Modules\Finance\Application\DTO\LedgerTxnRow;
use Modules\Finance\Domain\Contracts\LedgerEntryRepositoryInterface;
use Modules\Finance\Domain\Contracts\LedgerTransactionRepositoryInterface;

/**
 * Platform-wide finance overview (FIN-003, admin consumer; the controller
 * gates FINANCE_LEDGER_READ). Reads are explicit projections — no SELECT *,
 * single aggregate queries (N+1-free).
 *
 * @covers FIN-003
 */
final class FinanceOverviewQuery implements FinanceOverviewQueryInterface
{
    public function __construct(
        private readonly LedgerTransactionRepositoryInterface $transactions,
        private readonly LedgerEntryRepositoryInterface $entries,
    ) {
    }

    public function listAll(PageRequest $page, ?string $kind = null, ?int $orderId = null, ?string $payoutRef = null): PageResult
    {
        $result = $this->transactions->list($page, $kind, $orderId, $payoutRef);

        /** @var PageResult<LedgerTxnRow> $rows */
        $rows = new PageResult(
            array_map(
                static fn ($transaction): LedgerTxnRow => LedgerTxnRow::fromEntity($transaction),
                $result->items,
            ),
            $result->page,
            $result->perPage,
            $result->total,
        );

        return $rows;
    }

    public function totalsByPeriod(DateTimeImmutable $periodStart, DateTimeImmutable $periodEnd): array
    {
        $rows = $this->entries->totalsForPeriod(
            $periodStart->format('Y-m-d H:i:s'),
            $periodEnd->format('Y-m-d H:i:s'),
        );

        return array_map(
            static fn (array $row): FinanceTotals => FinanceTotals::fromRow($row),
            $rows,
        );
    }
}
