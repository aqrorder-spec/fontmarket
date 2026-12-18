<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Finance\Domain\Entities\PayoutRequest;

/**
 * Payout request repository (FIN-004/005). Only updateStatus() mutates rows
 * (status machine + approver/provider/processed-at bookkeeping) — every call
 * site is a guarded use case (ApprovePayout/ProcessPayout).
 *
 * @covers FIN-004 FIN-005
 */
interface PayoutRequestRepositoryInterface
{
    public function find(int $id): ?PayoutRequest;

    public function findByRef(string $payoutRef): ?PayoutRequest;

    /** Insert a new request; returns the id. */
    public function insert(PayoutRequest $request): int;

    /** Persist an updated request (already transitioned by the use case). */
    public function updateStatus(PayoutRequest $request): void;

    /** Creator-scoped listing (newest first). */
    public function listForCreator(int $creatorId, PageRequest $page): PageResult;

    /** Status-filtered listing (admin; null status = all). */
    public function listByStatus(?string $status, PageRequest $page): PageResult;
}
