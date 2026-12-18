<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Finance\Domain\Entities\PayoutReconciliationItem;

/**
 * Payout reconciliation item repository (FIN-006).
 *
 * @covers FIN-006
 */
interface PayoutReconciliationItemRepositoryInterface
{
    public function insert(PayoutReconciliationItem $item): int;

    public function find(int $id): ?PayoutReconciliationItem;

    /** Persist an observation result (status machine pending→matched|mismatched). */
    public function updateObservation(PayoutReconciliationItem $item): void;

    /** Any-scope listing (admin reconciliation page; newest first). */
    public function listAll(PageRequest $page): PageResult;
}
