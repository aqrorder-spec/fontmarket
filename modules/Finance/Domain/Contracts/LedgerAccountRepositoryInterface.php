<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Contracts;

use Modules\Finance\Domain\Entities\LedgerAccount;

/**
 * Ledger account repository (FIN-002). Accounts are lazily created per
 * (owner_type, creator_id, currency). The platform singleton per currency
 * is enforced HERE (domain-side): the UNIQUE index cannot guard NULL
 * creator_id rows (MySQL treats NULLs distinct).
 *
 * @covers FIN-002
 */
interface LedgerAccountRepositoryInterface
{
    /** Find or lazily create the creator account for (creatorId, currency). */
    public function findOrCreateCreatorAccount(int $creatorId, string $currency): LedgerAccount;

    /** Find or lazily create the platform singleton account for a currency. */
    public function findOrCreatePlatformAccount(string $currency): LedgerAccount;

    public function find(int $id): ?LedgerAccount;

    /**
     * F-05 (financial P0 wave): THE payout reservation anchor — the
     * creator's ledger account row for one (creator_id, currency)
     * (account_key UNIQUE 'creator:{id}:{currency}', ADR-0028), re-read
     * LOCKED FOR UPDATE inside the caller's open transaction. RequestPayout
     * and ProcessPayout lock THIS row first (the documented lock order:
     * creator account row, then payout request row) and compute the
     * available amount (ledger payable minus active reservations) inside
     * the same boundary — concurrent requests can never over-reserve one
     * creator's payable balance.
     *
     * MUST be called inside an open transaction.
     */
    public function lockForUpdate(int $accountId): ?LedgerAccount;

    /**
     * F-06 (financial P0 wave CI feedback, run 51433194636): resolve the
     * SAME creator (creator_id, currency) anchor by IDENTITY with a
     * locking read — and make it the FIRST statement of the caller's
     * transaction. A plain read before the lock (the find-then-lock
     * shape) establishes the InnoDB REPEATABLE READ snapshot BEFORE the
     * anchor lock is acquired: the winner's reservation commits while
     * the loser waits on the lock, but the loser's subsequent consistent
     * reads (the payable SUM, the active-reservations SUM) re-read the
     * pre-lock snapshot and NEVER see the winner's committed row — both
     * concurrent requests were accepted and over-reserved the payable.
     *
     * Locking reads always read the LATEST committed state and do not
     * establish the snapshot; with this call first, the first consistent
     * read afterwards happens under the lock and sees the winner's commit.
     *
     * Returns null when no creator account exists yet (the cold-create
     * branch: the caller falls back to findOrCreateCreatorAccount; the
     * unique (owner_type, creator_id, currency) index's gap lock covers
     * concurrent creators).
     *
     * MUST be the first read of the caller's transaction (and inside it).
     */
    public function lockCreatorAccountForUpdate(int $creatorId, string $currency): ?LedgerAccount;

    /**
     * P1-RF-01 (ADR-0032): the PLATFORM singleton's identity locking read —
     * the account_key ('platform:{currency}') unique-index equality executed
     * with FOR UPDATE on MySQLi (latest committed state, no snapshot), plain
     * read otherwise. Mirrors lockCreatorAccountForUpdate: consumers whose
     * boundary established the REPEATABLE READ snapshot BEFORE the allocation
     * anchor lock (the refund-adjustment flow: idempotency read first) must
     * resolve the platform account through THIS seam, or their consistent
     * account read re-reads the pre-lock snapshot and races the concurrent
     * winner's account creation.
     *
     * Returns null when no platform account exists yet (the cold-create
     * branch: the caller falls back to findOrCreatePlatformAccount; the
     * account_key UNIQUE is the physical backstop).
     */
    public function lockPlatformAccountForUpdate(string $currency): ?LedgerAccount;

    /**
     * Accounts of one creator (currency buckets for the payable summary).
     *
     * @return list<LedgerAccount>
     */
    public function listForCreator(int $creatorId): array;
}
