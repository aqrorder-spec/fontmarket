<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Finance\Application\Contracts\CreatorStatementQueryInterface;
use Modules\Finance\Application\DTO\StatementSummary;
use Modules\Finance\Domain\Contracts\CreatorStatementRepositoryInterface;

/**
 * Creator-scoped statement listing (FIN-003): creator id is the scope, so a
 * foreign creator simply sees their own (likely empty) history — never
 * another creator's statements (IDOR discipline).
 *
 * @covers FIN-003
 */
final class CreatorStatementQuery implements CreatorStatementQueryInterface
{
    public function __construct(
        private readonly CreatorStatementRepositoryInterface $statements,
    ) {
    }

    public function listForCreator(int $creatorId, PageRequest $page): PageResult
    {
        return $this->statements->listForCreator($creatorId, $page);
    }
}
