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
    /**
     * The status mutation — a CONDITIONAL transition (audit FIN-001,
     * wave 3): the write carries the expected source status and succeeds
     * only while the row still holds it (compare-and-set); zero affected
     * rows -> false, the payout raced past the expected state and the
     * caller surfaces the typed transition failure.
     *
     * @return bool true when the row moved under this call's expected state
     */
    public function updateStatus(PayoutRequest $request, string $expectedStatus): bool;

    /**
     * Payout-request serialization point (audit FIN-001, wave 3): re-read
     * the row LOCKED FOR UPDATE inside the CALLER'S open database
     * transaction — on MySQL/InnoDB a parallel payout worker blocks here
     * until the first boundary commits, making the post-lock state re-read
     * race-free (the settlement protocol's lockForUpdate discipline).
     * The SQLite lane degrades to a plain re-read inside the caller's
     * transaction (storage-level serialization already holds there).
     *
     * MUST be called inside an open transaction; returns null when the
     * row vanished.
     */
    public function lockForUpdate(int $payoutRequestId): ?PayoutRequest;

    /**
     * F-05 (financial P0 wave): the ACTIVE payout reservations of a
     * (creator_id, currency) pair — the SUM of every request in
     * requested|approved status (the states that can still result in
     * money leaving the account). rejected/failed release their slice;
     * processed converted into the completed payout ledger movement.
     * MUST be read inside the caller's anchor-locked transaction.
     */
    public function activeReservedMinorFor(int $creatorId, string $currency): int;

    /** Creator-scoped listing (newest first). */
    public function listForCreator(int $creatorId, PageRequest $page): PageResult;

    /** Status-filtered listing (admin; null status = all). */
    public function listByStatus(?string $status, PageRequest $page): PageResult;
}
