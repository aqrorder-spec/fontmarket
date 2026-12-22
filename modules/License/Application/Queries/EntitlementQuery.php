<?php

declare(strict_types=1);

namespace Modules\License\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Application\Contracts\EntitlementQueryInterface;
use Modules\License\Application\DTO\EntitlementDetail;
use Modules\License\Application\DTO\EntitlementSummary;
use Modules\License\Infrastructure\Models\EntitlementsModel;

/**
 * Buyer purchase-library read side (LIC-004) + STR-008 authorization read.
 *
 * Cross-module READ via SQL JOIN (order_items / orders / license_snapshots)
 * is the accepted read pattern per REA-MAP §8 spirit — same projection
 * discipline Catalog/Search apply to font_families: explicit columns only,
 * bounded pagination, deterministic id tie-breaker, no SELECT *.
 *
 * Product display identity is taken from order_items (the purchase
 * snapshot), never from a live products join — later product renames must
 * not rewrite a buyer's purchase record (invariant 11).
 *
 * RECONCILED against the Order module's 0700 migration (same-wave sibling,
 * now on disk): the joined orders/order_items columns below match the
 * frozen OrderWithItems row contract and the real
 * orders/order_items columns exactly (order_number, status, currency,
 * subtotal/discount/fee/tax/total minor, placed_at/paid_at;
 * product_display_name, product_slug, quantity, unit_price_minor).
 *
 * @covers LIC-004 STR-008
 */
final class EntitlementQuery implements EntitlementQueryInterface
{
    /**
     * Explicit joined projection (never SELECT * — PRD §27.2 rule 3).
     *
     * granted_at is the entitlement row's own created_at (issuance time);
     * paid_at is the order's payment timestamp from the frozen order row.
     */
    private const LIBRARY_PROJECTION = 'entitlements.id, entitlements.order_id, entitlements.product_id, '
        . 'entitlements.asset_version_id, entitlements.status, entitlements.created_at AS granted_at, '
        . 'order_items.product_display_name, order_items.product_slug, '
        . 'license_snapshots.terms_snapshot, '
        . 'orders.order_number, orders.paid_at';

    /** Detail adds the status/reason + price-basis + template-version columns. */
    private const DETAIL_PROJECTION = 'entitlements.id, entitlements.order_id, entitlements.product_id, '
        . 'entitlements.asset_version_id, entitlements.status, entitlements.status_reason, '
        . 'entitlements.created_at AS granted_at, '
        . 'order_items.product_display_name, order_items.product_slug, '
        . 'license_snapshots.terms_snapshot, license_snapshots.template_version, '
        . 'license_snapshots.currency, license_snapshots.price_minor, '
        . 'orders.order_number, orders.paid_at';

    public function __construct(private readonly EntitlementsModel $model)
    {
    }

    /**
     * @return PageResult<EntitlementSummary>
     */
    public function listForBuyer(int $buyerId, PageRequest $page): PageResult
    {
        $total = $this->model->builder()
            ->where('entitlements.buyer_id', $buyerId)
            ->join('order_items', 'order_items.id = entitlements.order_item_id')
            ->join('license_snapshots', 'license_snapshots.id = entitlements.license_snapshot_id')
            ->join('orders', 'orders.id = entitlements.order_id')
            ->countAllResults();

        $rows = $this->model->builder()
            ->select(self::LIBRARY_PROJECTION)
            ->where('entitlements.buyer_id', $buyerId)
            ->join('order_items', 'order_items.id = entitlements.order_item_id')
            ->join('license_snapshots', 'license_snapshots.id = entitlements.license_snapshot_id')
            ->join('orders', 'orders.id = entitlements.order_id')
            ->orderBy('entitlements.id', 'ASC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        return new PageResult(
            array_map(static fn (array $row): EntitlementSummary => EntitlementSummary::fromRow($row), $rows),
            $page->page,
            $page->perPage,
            $total,
        );
    }

    public function findForBuyer(int $buyerId, int $entitlementId): ?EntitlementDetail
    {
        $row = $this->model->builder()
            ->select(self::DETAIL_PROJECTION)
            ->where('entitlements.buyer_id', $buyerId)
            ->where('entitlements.id', $entitlementId)
            ->join('order_items', 'order_items.id = entitlements.order_item_id')
            ->join('license_snapshots', 'license_snapshots.id = entitlements.license_snapshot_id')
            ->join('orders', 'orders.id = entitlements.order_id')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : EntitlementDetail::fromRow($row);
    }

    public function findActiveForAssetVersion(int $userId, int $assetVersionId): ?EntitlementDetail
    {
        // Snapshot asset_version_id equality ONLY — expiry semantics and
        // upgrade-to-newer-version policy are TBD (no invented logic).
        $row = $this->model->builder()
            ->select(self::DETAIL_PROJECTION)
            ->where('entitlements.buyer_id', $userId)
            ->where('entitlements.status', 'active')
            ->where('entitlements.asset_version_id', $assetVersionId)
            ->join('order_items', 'order_items.id = entitlements.order_item_id')
            ->join('license_snapshots', 'license_snapshots.id = entitlements.license_snapshot_id')
            ->join('orders', 'orders.id = entitlements.order_id')
            ->orderBy('entitlements.id', 'ASC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : EntitlementDetail::fromRow($row);
    }

    public function findActiveForProduct(int $userId, int $productId): ?EntitlementDetail
    {
        // Product-scoped ACTIVE entitlement (ADR-0026 review-eligibility
        // seam): same ACTIVE-only semantics as findActiveForAssetVersion;
        // revoked entitlements do not qualify. Product equality only —
        // expiry semantics stay TBD (no invented logic).
        $row = $this->model->builder()
            ->select(self::DETAIL_PROJECTION)
            ->where('entitlements.buyer_id', $userId)
            ->where('entitlements.status', 'active')
            ->where('entitlements.product_id', $productId)
            ->join('order_items', 'order_items.id = entitlements.order_item_id')
            ->join('license_snapshots', 'license_snapshots.id = entitlements.license_snapshot_id')
            ->join('orders', 'orders.id = entitlements.order_id')
            ->orderBy('entitlements.id', 'ASC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : EntitlementDetail::fromRow($row);
    }
}
