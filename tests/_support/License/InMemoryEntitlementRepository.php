<?php

declare(strict_types=1);

namespace Tests\Support\License;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Domain\Contracts\EntitlementRepositoryInterface;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\License\Domain\Enums\EntitlementStatus;

/**
 * In-memory entitlement repository (License module test lanes): satisfies
 * the domain repository contract with array storage so issuance/status
 * command tests never touch a database. insertWithSnapshot mirrors the real
 * repository's paired insert (snapshot id assigned, entitlement row points
 * back at it).
 *
 * Deliberately NOT final (PM2-REM-01, 2026-12-28): the stale-read racing
 * doubles SUBCLASS this fake (overriding only the raced seam methods) so
 * the GREEN half's conditional-contract change to updateStatus cannot
 * break the doubles — the subclass inherits the new signature untouched
 * (the RacingOrderRepository lesson: a double re-declaring an interface
 * method dies at the GREEN signature change).
 */
class InMemoryEntitlementRepository implements EntitlementRepositoryInterface
{
    /** @var array<int, Entitlement> entitlement id => stored entitlement */
    public array $rows = [];

    /** @var array<int, LicenseSnapshot> snapshot id => paired snapshot */
    public array $snapshots = [];

    private int $nextEntitlementId = 1;
    private int $nextSnapshotId    = 1;

    public function insertWithSnapshot(LicenseSnapshot $snapshot, Entitlement $entitlement): int
    {
        $snapshotId    = $this->nextSnapshotId++;
        $entitlementId = $this->nextEntitlementId++;

        $this->snapshots[$snapshotId] = LicenseSnapshot::fromRow(
            array_merge($snapshot->toRow(), ['id' => $snapshotId]),
        );
        $this->rows[$entitlementId] = Entitlement::fromRow(
            array_merge($entitlement->toRow(), [
                'id'                 => $entitlementId,
                'license_snapshot_id' => $snapshotId,
            ]),
        );

        return $entitlementId;
    }

    public function findByOrderItemId(int $orderItemId): ?Entitlement
    {
        foreach ($this->rows as $entitlement) {
            if ($entitlement->orderItemId === $orderItemId) {
                return $entitlement;
            }
        }

        return null;
    }

    public function findById(int $entitlementId): ?Entitlement
    {
        return $this->rows[$entitlementId] ?? null;
    }

    public function findForBuyerById(int $buyerId, int $entitlementId): ?Entitlement
    {
        $entitlement = $this->rows[$entitlementId] ?? null;

        return $entitlement !== null && $entitlement->buyerId === $buyerId ? $entitlement : null;
    }

    public function findForBuyer(int $buyerId, PageRequest $pageRequest): PageResult
    {
        $scoped = array_values(
            array_filter($this->rows, static fn (Entitlement $e): bool => $e->buyerId === $buyerId),
        );

        $total  = count($scoped);
        $window = array_slice($scoped, $pageRequest->offset(), $pageRequest->perPage);

        return new PageResult($window, $pageRequest->page, $pageRequest->perPage, $total);
    }

    public function findActiveForBuyerAndAssetVersion(int $buyerId, int $assetVersionId): ?Entitlement
    {
        foreach ($this->rows as $entitlement) {
            if (
                $entitlement->buyerId === $buyerId
                && $entitlement->assetVersionId === $assetVersionId
                && $entitlement->status->value === 'active'
            ) {
                return $entitlement;
            }
        }

        return null;
    }

    /**
     * CONDITIONAL status transition (PM2-LIC-02, 2026-12-28): mirrors the
     * database repository's `WHERE id AND status = expectedFrom` + verdict
     * — a row that left the expected state (or vanished) answers false and
     * moves NOTHING; a row still in it is replaced and answers true. The
     * MAP's no-self-loop property makes a false verdict always the raced
     * row (never a value-identical no-op), matching the real contract.
     */
    public function updateStatus(Entitlement $entitlement, EntitlementStatus $expectedFrom): bool
    {
        $id = $entitlement->id ?? throw new \InvalidArgumentException('Cannot update an entitlement without an id.');

        $stored = $this->rows[$id] ?? null;

        if ($stored === null || $stored->status !== $expectedFrom) {
            return false;
        }

        $this->rows[$id] = $entitlement;

        return true;
    }
}
