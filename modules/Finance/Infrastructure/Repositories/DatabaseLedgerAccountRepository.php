<?php

declare(strict_types=1);

namespace Modules\Finance\Infrastructure\Repositories;

use Modules\Finance\Domain\Contracts\LedgerAccountRepositoryInterface;
use Modules\Finance\Domain\Entities\LedgerAccount;
use Modules\Finance\Infrastructure\Models\LedgerAccountModel;
use Common\Time\Clock;

/**
 * ledger_accounts database repository (FIN-002). Creator accounts are
 * lazily created per (creator, currency); the PLATFORM singleton per
 * currency is enforced HERE (domain-side) because MySQL UNIQUE indexes
 * treat NULL creator_id rows as distinct — the index cannot guard it.
 *
 * @covers FIN-002
 */
final class DatabaseLedgerAccountRepository implements LedgerAccountRepositoryInterface
{
    public function __construct(
        private readonly LedgerAccountModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function findOrCreateCreatorAccount(int $creatorId, string $currency): LedgerAccount
    {
        $row = $this->model->builder()
            ->select('id, owner_type, creator_id, currency, created_at, updated_at')
            ->where('owner_type', LedgerAccount::OWNER_CREATOR)
            ->where('creator_id', $creatorId)
            ->where('currency', $currency)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        if (is_array($row)) {
            return LedgerAccount::fromRow($row);
        }

        return $this->insertAccount(LedgerAccount::OWNER_CREATOR, $creatorId, $currency);
    }

    public function findOrCreatePlatformAccount(string $currency): LedgerAccount
    {
        $row = $this->model->builder()
            ->select('id, owner_type, creator_id, currency, created_at, updated_at')
            ->where('owner_type', LedgerAccount::OWNER_PLATFORM)
            ->where('currency', $currency)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        if (is_array($row)) {
            return LedgerAccount::fromRow($row);
        }

        // Domain-side singleton guard (NULL creator_id rows are invisible to
        // the UNIQUE index; the read-then-insert window stays protected by
        // the surrounding DB transaction of the settlement append).
        return $this->insertAccount(LedgerAccount::OWNER_PLATFORM, null, $currency);
    }

    /**
     * F-05 payout reservation anchor (mirrors the attempt/transaction
     * lock pattern): MySQL/InnoDB executes the SELECT with FOR UPDATE —
     * RequestPayout/ProcessPayout serialize on the creator's
     * (creator_id, currency) account row and compute the available
     * amount inside the boundary. Non-MySQLi drivers (the SQLite test
     * lane) take the plain in-transaction re-read.
     */
    public function lockForUpdate(int $accountId): ?LedgerAccount
    {
        $db = $this->model->db();

        if ($db->DBDriver !== 'MySQLi') {
            return $this->find($accountId);
        }

        $compiled = $this->model->builder()
            ->select('id, owner_type, creator_id, currency, created_at, updated_at')
            ->where('id', $accountId)
            ->limit(1)
            ->getCompiledSelect();

        $row = $db->query($compiled . ' FOR UPDATE')->getRowArray();

        return $row === null ? null : LedgerAccount::fromRow($row);
    }

    /**
     * F-06 (run 51433194636 feedback): the IDENTITY locking read — the
     * SAME (owner_type, creator_id, currency) unique-index equality
     * lookup executed with FOR UPDATE, designed to be the FIRST
     * statement of the caller's transaction. See the interface
     * docblock: any plain read before the anchor lock establishes the
     * InnoDB REPEATABLE READ snapshot, and every later consistent read
     * (the availability SUMs) re-reads that pre-lock snapshot — the
     * concurrent winner's committed reservation stays invisible and the
     * boundary over-reserves. The locking read itself always reads the
     * latest committed state and does not establish the snapshot, so the
     * SUMs after it run under the lock on current data. Null = the
     * cold-create branch (caller falls back to findOrCreate).
     */
    public function lockCreatorAccountForUpdate(int $creatorId, string $currency): ?LedgerAccount
    {
        $db = $this->model->db();

        if ($db->DBDriver !== 'MySQLi') {
            return $this->findCreatorAccount($creatorId, $currency);
        }

        $compiled = $this->model->builder()
            ->select('id, owner_type, creator_id, currency, created_at, updated_at')
            ->where('owner_type', LedgerAccount::OWNER_CREATOR)
            ->where('creator_id', $creatorId)
            ->where('currency', $currency)
            ->limit(1)
            ->getCompiledSelect();

        $row = $db->query($compiled . ' FOR UPDATE')->getRowArray();

        return $row === null ? null : LedgerAccount::fromRow($row);
    }

    /** Plain identity read (the non-MySQLi arm of the locking lookup). */
    private function findCreatorAccount(int $creatorId, string $currency): ?LedgerAccount
    {
        $row = $this->model->builder()
            ->select('id, owner_type, creator_id, currency, created_at, updated_at')
            ->where('owner_type', LedgerAccount::OWNER_CREATOR)
            ->where('creator_id', $creatorId)
            ->where('currency', $currency)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? LedgerAccount::fromRow($row) : null;
    }

    /**
     * P1-RF-01 (ADR-0032): the platform singleton's identity locking read —
     * the account_key ('platform:{currency}') unique-index equality with
     * FOR UPDATE on MySQLi (latest committed state, does not establish the
     * REPEATABLE READ snapshot), plain read otherwise. Null = the
     * cold-create branch (the caller falls back to findOrCreate).
     */
    public function lockPlatformAccountForUpdate(string $currency): ?LedgerAccount
    {
        $db = $this->model->db();

        $compiled = $this->model->builder()
            ->select('id, owner_type, creator_id, currency, created_at, updated_at')
            ->where('account_key', LedgerAccount::deriveAccountKey(LedgerAccount::OWNER_PLATFORM, null, $currency))
            ->limit(1)
            ->getCompiledSelect();

        $suffix = $db->DBDriver === 'MySQLi' ? ' FOR UPDATE' : '';
        $row    = $db->query($compiled . $suffix)->getRowArray();

        return $row === null ? null : LedgerAccount::fromRow($row);
    }

    public function find(int $id): ?LedgerAccount
    {
        $row = $this->model->builder()
            ->select('id, owner_type, creator_id, currency, created_at, updated_at')
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getResultArray()[0] ?? null;

        return is_array($row) ? LedgerAccount::fromRow($row) : null;
    }

    public function listForCreator(int $creatorId): array
    {
        $rows = $this->model->builder()
            ->select('id, owner_type, creator_id, currency, created_at, updated_at')
            ->where('owner_type', LedgerAccount::OWNER_CREATOR)
            ->where('creator_id', $creatorId)
            ->orderBy('currency', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): LedgerAccount => LedgerAccount::fromRow($row), $rows);
    }

    private function insertAccount(string $ownerType, ?int $creatorId, string $currency): LedgerAccount
    {
        $now = $this->clock->nowString();

        $builder = $this->model->builder();
        $builder->insert([
            'owner_type'  => $ownerType,
            'creator_id'  => $creatorId,
            'currency'    => $currency,
            // ADR-0028 (FIN-SCHEMA-001): the non-null physical anchor of the
            // (owner, creator, currency) identity — UNIQUE(account_key) backs
            // the platform singleton per currency under races.
            'account_key' => LedgerAccount::deriveAccountKey($ownerType, $creatorId, $currency),
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);

        return new LedgerAccount(
            (int) $this->model->db->insertID(),
            $ownerType,
            $creatorId,
            $currency,
            null,
            null,
        );
    }
}
