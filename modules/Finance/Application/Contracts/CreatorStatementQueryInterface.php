<?php

declare(strict_types=1);

namespace Modules\Finance\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Finance\Application\DTO\StatementSummary;

/**
 * Creator-scoped statement read seam (FIN-003). Consumer surfaces gate with
 * CREATOR_SELF_READ + creator ownership; the query itself is creator-scoped
 * (foreign creator ids return only that creator's rows — never another's).
 *
 * @covers FIN-003
 */
interface CreatorStatementQueryInterface
{
    /**
     * @return PageResult<StatementSummary>
     */
    public function listForCreator(int $creatorId, PageRequest $page): PageResult;
}
