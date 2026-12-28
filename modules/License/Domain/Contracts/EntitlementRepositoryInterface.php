<?php

declare(strict_types=1);

namespace Modules\License\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\License\Domain\Enums\EntitlementStatus;

/**
 * Repository contract for entitlements (LIC-003..LIC-005).
 *
 * Cross-module presentation reads (JOIN order_items / orders /
 * license_snapshots for the purchase library and receipts) live on the
 * Application query seam (EntitlementQueryInterface) — this contract is the
 * pure entitlements-table write/read surface used by the issuance and
 * status-change commands.
 *
 * @covers LIC-003 LIC-004 LIC-005
 */
interface EntitlementRepositoryInterface
{
    /**
     * Insert the license_snapshots + entitlements pair on the shared
     * connection; returns the new entitlement id. The caller
     * (IssueEntitlementsForOrder) owns the surrounding transaction —
     * idempotency comes from the caller's findByOrderItemId guard plus the
     * UNIQUE order_item_id constraint (invariant 6).
     */
    public function insertWithSnapshot(LicenseSnapshot $snapshot, Entitlement $entitlement): int;

    /** Idempotency guard: one entitlement per order item. */
    public function findByOrderItemId(int $orderItemId): ?Entitlement;

    /** Straight id lookup (status-change command loads its target here). */
    public function findById(int $entitlementId): ?Entitlement;

    /** Buyer-scoped row for the ownership check on self-service reads. */
    public function findForBuyerById(int $buyerId, int $entitlementId): ?Entitlement;

    /**
     * Buyer-scoped, bounded, deterministic listing (LIC-004 basis).
     *
     * @return PageResult<Entitlement>
     */
    public function findForBuyer(int $buyerId, PageRequest $pageRequest): PageResult;

    /**
     * STR-008 authorization lookup: ACTIVE entitlement of this buyer whose
     * license snapshot pinned exactly this asset version. Match policy is
     * snapshot asset_version_id equality only (entitlement expiry and
     * upgrade-to-newer-version semantics are TBD — documented TBDs, never
     * invented here).
     */
    public function findActiveForBuyerAndAssetVersion(int $buyerId, int $assetVersionId): ?Entitlement;

    /**
     * Persist an AUTHORIZED status transition (status, status_reason,
     * status_changed_at, updated_at). CONDITIONAL on the row still holding
     * $expectedFrom (PM2-LIC-02, 2026-12-28 — the PM1-CHK-01 shape): the
     * UPDATE carries `WHERE id AND status = expectedFrom` and reports its
     * affected-rows verdict, so a transition racing another writer off the
     * expected state moves NOTHING and returns false (the caller surfaces
     * the typed transition failure re-derived from the row's CURRENT
     * committed state). The caller validated the transition through
     * TransitionGuard on EntitlementStatus::MAP (LIC-005) — and the MAP has
     * no self-loops, so a legal transition ALWAYS changes the status: a
     * false verdict is always the raced row, never a value-identical no-op.
     */
    public function updateStatus(Entitlement $entitlement, EntitlementStatus $expectedFrom): bool;
}
