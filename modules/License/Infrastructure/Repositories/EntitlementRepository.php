<?php

declare(strict_types=1);

namespace Modules\License\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Domain\Contracts\EntitlementRepositoryInterface;
use Modules\License\Domain\Contracts\LicenseSnapshotRepositoryInterface;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\License\Domain\Enums\EntitlementStatus;
use Modules\License\Infrastructure\Models\EntitlementsModel;

/**
 * CI4 query-builder repository for entitlements (LIC-003..LIC-005).
 *
 * Explicit projections only (PRD §27.2 rule 3 — no SELECT *), bounded
 * pagination with deterministic id tie-breaker, writes through the model's
 * allowed-field protection.
 *
 * insertWithSnapshot() persists the license_snapshots + entitlements pair
 * on the shared connection inside the caller-owned transaction
 * (IssueEntitlementsForOrder scopes transBegin/transCommit; both inserts
 * share the transaction — the outbox appends happen in the same scope).
 *
 * @covers LIC-003 LIC-004 LIC-005
 */
final class EntitlementRepository implements EntitlementRepositoryInterface
{
    /** Explicit projection: never SELECT * (PRD §27.2). */
    private const PROJECTION = 'id, buyer_id, order_id, order_item_id, product_id, asset_version_id, '
        . 'license_snapshot_id, status, status_reason, status_changed_at, created_at, updated_at';

    public function __construct(
        private readonly EntitlementsModel $model,
        private readonly LicenseSnapshotRepositoryInterface $snapshots,
    ) {
    }

    public function insertWithSnapshot(LicenseSnapshot $snapshot, Entitlement $entitlement): int
    {
        // Both inserts run on the shared connection — the caller
        // (IssueEntitlementsForOrder) owns the transaction, so the pair
        // commits or rolls back atomically (invariant 15 scope). The
        // snapshot insert (created_at from the Clock) happens first so
        // the entitlement row can reference it.
        $snapshotId = $this->snapshots->insert($snapshot);

        if ($snapshotId <= 0) {
            throw new \RuntimeException('license_snapshots insert failed; issuance transaction rolled back.');
        }

        // The paired row points at the snapshot persisted above.
        $entitlementRow = $entitlement->toRow();
        $entitlementRow['license_snapshot_id'] = $snapshotId;

        $entitlementId = (int) $this->model->insert($entitlementRow, true);

        if ($entitlementId <= 0) {
            throw new \RuntimeException('entitlements insert failed; issuance transaction rolled back.');
        }

        return $entitlementId;
    }

    public function findByOrderItemId(int $orderItemId): ?Entitlement
    {
        return $this->findOneWhere(['order_item_id' => $orderItemId]);
    }

    public function findById(int $entitlementId): ?Entitlement
    {
        return $this->findOneWhere(['id' => $entitlementId]);
    }

    public function findForBuyerById(int $buyerId, int $entitlementId): ?Entitlement
    {
        return $this->findOneWhere(['buyer_id' => $buyerId, 'id' => $entitlementId]);
    }

    public function findForBuyer(int $buyerId, PageRequest $pageRequest): PageResult
    {
        $total = $this->model->builder()
            ->where('buyer_id', $buyerId)
            ->countAllResults();

        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('buyer_id', $buyerId)
            ->orderBy('id', 'ASC')
            ->limit($pageRequest->perPage, $pageRequest->offset())
            ->get()
            ->getResultArray();

        return new PageResult(
            array_map(static fn (array $row): Entitlement => Entitlement::fromRow($row), $rows),
            $pageRequest->page,
            $pageRequest->perPage,
            $total,
        );
    }

    public function findActiveForBuyerAndAssetVersion(int $buyerId, int $assetVersionId): ?Entitlement
    {
        return $this->findOneWhere([
            'buyer_id'         => $buyerId,
            'asset_version_id' => $assetVersionId,
            'status'           => 'active',
        ]);
    }

    /**
     * CONDITIONAL status transition (PM2-LIC-02, 2026-12-28 — the
     * PM1-CHK-01 shape): the UPDATE carries `WHERE id AND status =
     * $expectedFrom` plus the affected-rows verdict, so a transition
     * racing another writer off the expected state moves NOTHING and
     * answers false. The EntitlementStatus::MAP has no self-loops, so a
     * legal transition always CHANGES the status — a zero-rows verdict is
     * always the raced/moved row (or a vanished row), never a
     * value-identical no-op: no disambiguation read is needed.
     */
    public function updateStatus(Entitlement $entitlement, EntitlementStatus $expectedFrom): bool
    {
        $id = $entitlement->id ?? throw new \InvalidArgumentException('Cannot update an entitlement without an id.');

        $row = $entitlement->toRow();

        // The identity column never rides the update payload (id-stable).
        unset($row['id']);

        $this->model->builder()
            ->where('id', $id)
            ->where('status', $expectedFrom->value)
            ->update($row);

        return $this->model->db()->affectedRows() > 0;
    }

    /**
     * Single-row lookup with an explicit projection.
     *
     * @param array<string, int> $where
     */
    private function findOneWhere(array $where): ?Entitlement
    {
        $builder = $this->model->builder()->select(self::PROJECTION);

        foreach ($where as $column => $value) {
            $builder->where($column, $value);
        }

        $row = $builder->limit(1)->get()->getRowArray();

        return $row === null ? null : Entitlement::fromRow($row);
    }
}
