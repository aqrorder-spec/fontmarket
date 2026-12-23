<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Delivery\Domain\Contracts\DownloadGrantRepositoryInterface;
use Modules\Delivery\Domain\Entities\DownloadGrant;
use Modules\Delivery\Domain\Enums\GrantStatus;
use Modules\Delivery\Infrastructure\Models\DownloadGrantModel;

/**
 * CI4 query-builder repository for download_grants (STR-008).
 *
 * Explicit projections only (PRD §27.2 rule 3 — no SELECT *); values are
 * bound/escaped by the query builder; datetime strings come from the
 * injected Clock. Single-writes only at this level — the multi-write
 * atomicity (grant insert + granted event + outbox appends) is scoped by
 * the RequestDownload command's caller-owned transaction (License
 * IssueEntitlementsForOrder pattern), which this repository happily
 * joins because both run on the shared default connection.
 *
 * @covers STR-008
 */
final class DatabaseDownloadGrantRepository implements DownloadGrantRepositoryInterface
{
    /** Explicit projection: never SELECT * (PRD §27.2). */
    private const PROJECTION = 'id, grant_ref, entitlement_id, buyer_id, asset_version_id, '
        . 'object_key, delivery_mode, url, status, attempts, expires_at, created_at, updated_at';

    public function __construct(
        private readonly DownloadGrantModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function find(int $id): ?DownloadGrant
    {
        return $this->findOneWhere(['id' => $id]);
    }

    public function findByRef(string $grantRef): ?DownloadGrant
    {
        return $this->findOneWhere(['grant_ref' => $grantRef]);
    }

    public function latestActiveForBuyer(int $entitlementId, int $buyerId): ?DownloadGrant
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('entitlement_id', $entitlementId)
            ->where('buyer_id', $buyerId)
            ->where('status', GrantStatus::ISSUED->value)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : DownloadGrant::fromRow($row);
    }

    public function insert(DownloadGrant $grant): DownloadGrant
    {
        $row = $grant->toRow();

        // Clock-stamped timestamps stay authoritative (see model docblock).
        $row['created_at'] = $this->clock->nowString();
        $row['updated_at'] = $this->clock->nowString();

        $id = (int) $this->model->insert($row, true);

        if ($id <= 0) {
            throw new \RuntimeException('download_grants insert failed; the delivery transaction rolls back.');
        }

        return $grant->withIdentity($id, $row['created_at'], $row['updated_at']);
    }

    public function markRedeemed(int $id, \DateTimeImmutable $at): bool
    {
        // DEL-001 (wave 3): atomic redemption — `WHERE status = 'issued'`.
        $this->model->builder()
            ->where('id', $id)
            ->where('status', GrantStatus::ISSUED->value)
            ->update([
                'status'     => GrantStatus::REDEEMED->value,
                'updated_at' => $at->format('Y-m-d H:i:s'),
            ]);

        return $this->model->db()->affectedRows() > 0;
    }

    public function markExpired(int $id, \DateTimeImmutable $at): bool
    {
        // DEL-001 (wave 3): the lazy expiry never overwrites a redemption
        // that landed first.
        $this->model->builder()
            ->where('id', $id)
            ->where('status', GrantStatus::ISSUED->value)
            ->update([
                'status'     => GrantStatus::EXPIRED->value,
                'updated_at' => $at->format('Y-m-d H:i:s'),
            ]);

        return $this->model->db()->affectedRows() > 0;
    }

    public function countIssuedSince(int $entitlementId, \DateTimeImmutable $since): int
    {
        return $this->model->builder()
            ->where('entitlement_id', $entitlementId)
            ->where('created_at >=', $since->format('Y-m-d H:i:s'))
            ->where('status !=', GrantStatus::REVOKED->value)
            ->countAllResults();
    }

    public function listExpired(\DateTimeImmutable $at, int $limit): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('status', GrantStatus::ISSUED->value)
            ->where('expires_at <', $at->format('Y-m-d H:i:s'))
            ->orderBy('id', 'ASC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): DownloadGrant => DownloadGrant::fromRow($row), $rows);
    }

    public function listForBuyerEntitlement(int $buyerId, int $entitlementId, int $limit = 50): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('buyer_id', $buyerId)
            ->where('entitlement_id', $entitlementId)
            ->orderBy('id', 'DESC')
            ->limit(max(1, $limit))
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): DownloadGrant => DownloadGrant::fromRow($row), $rows);
    }

    /**
     * Single-row lookup with an explicit projection.
     *
     * @param array<string, int|string> $where
     */
    private function findOneWhere(array $where): ?DownloadGrant
    {
        $builder = $this->model->builder()->select(self::PROJECTION);

        foreach ($where as $column => $value) {
            $builder->where($column, $value);
        }

        $row = $builder->limit(1)->get()->getRowArray();

        return $row === null ? null : DownloadGrant::fromRow($row);
    }
}
