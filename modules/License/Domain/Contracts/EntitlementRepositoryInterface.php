<?php

declare(strict_types=1);

namespace Modules\License\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;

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
     * Persist an authorized status transition (status, status_reason,
     * status_changed_at, updated_at). The caller validated the transition
     * through TransitionGuard on EntitlementStatus::MAP (LIC-005).
     */
    public function updateStatus(Entitlement $entitlement): void;
}
