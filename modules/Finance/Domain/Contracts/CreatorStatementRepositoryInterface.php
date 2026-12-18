<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use DateTimeImmutable;
use Modules\Finance\Domain\Entities\CreatorStatement;

/**
 * Creator statement repository (FIN-003). Insertion is idempotent per
 * (creator, period, currency) — the UNIQUE key backs findByPeriod so
 * GenerateCreatorStatement can return the existing row id on re-runs.
 *
 * @covers FIN-003
 */
interface CreatorStatementRepositoryInterface
{
    public function insert(CreatorStatement $statement): int;

    public function find(int $id): ?CreatorStatement;

    /** Idempotency probe: statement for (creator, period, currency) exists? */
    public function findByPeriod(int $creatorId, DateTimeImmutable $periodStart, DateTimeImmutable $periodEnd, string $currency): ?CreatorStatement;

    /** Creator-scoped listing (newest first). */
    public function listForCreator(int $creatorId, PageRequest $page): PageResult;
}
