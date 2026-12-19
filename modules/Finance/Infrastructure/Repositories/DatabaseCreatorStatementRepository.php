<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use DateTimeImmutable;
use Modules\Finance\Domain\Contracts\CreatorStatementRepositoryInterface;
use Modules\Finance\Domain\Entities\CreatorStatement;
use Modules\Finance\Infrastructure\Models\CreatorStatementModel;

/**
 * creator_statements database repository (FIN-003). Insertion is idempotent
 * per (creator, period, currency) — findByPeriod reads the UNIQUE-backed row
 * so GenerateCreatorStatement can return the existing id on re-runs.
 *
 * @covers FIN-003
 */
final class DatabaseCreatorStatementRepository implements CreatorStatementRepositoryInterface
{
    private const COLUMNS = 'id, creator_id, period_start, period_end, currency, gross_minor, fee_minor, refund_minor, adjustment_minor, payable_minor, generated_at';

    public function __construct(
        private readonly CreatorStatementModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insert(CreatorStatement $statement): int
    {
        $now = $this->clock->nowString();

        $builder = $this->model->builder();
        $builder->insert([
            'creator_id'       => $statement->creatorId,
            'period_start'    => $statement->periodStart->format('Y-m-d H:i:s'),
            'period_end'      => $statement->periodEnd->format('Y-m-d H:i:s'),
            'currency'        => $statement->currency,
            'gross_minor'     => $statement->grossMinor,
            'fee_minor'       => $statement->feeMinor,
            'refund_minor'    => $statement->refundMinor,
            'adjustment_minor' => $statement->adjustmentMinor,
            'payable_minor'   => $statement->payableMinor,
            'generated_at'    => $statement->generatedAt?->format('Y-m-d H:i:s') ?? $now,
            'created_at'      => $now,
            'updated_at'     => $now,
        ]);

        return (int) $this->model->db->insertID();
    }

    public function find(int $id): ?CreatorStatement
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? CreatorStatement::fromRow($row) : null;
    }

    public function findByPeriod(int $creatorId, DateTimeImmutable $periodStart, DateTimeImmutable $periodEnd, string $currency): ?CreatorStatement
    {
        $row = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('creator_id', $creatorId)
            ->where('period_start', $periodStart->format('Y-m-d H:i:s'))
            ->where('period_end', $periodEnd->format('Y-m-d H:i:s'))
            ->where('currency', $currency)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? CreatorStatement::fromRow($row) : null;
    }

    public function listForCreator(int $creatorId, PageRequest $page): PageResult
    {
        $total = $this->model->builder()
            ->where('creator_id', $creatorId)
            ->countAllResults(false);

        $rows = $this->model->builder()
            ->select(self::COLUMNS)
            ->where('creator_id', $creatorId)
            ->orderBy('period_start', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $items = array_map(static fn (array $row): CreatorStatement => CreatorStatement::fromRow($row), $rows);

        return new PageResult($items, $page->page, $page->perPage, $total);
    }
}
