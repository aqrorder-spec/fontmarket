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
     * Accounts of one creator (currency buckets for the payable summary).
     *
     * @return list<LedgerAccount>
     */
    public function listForCreator(int $creatorId): array;
}
