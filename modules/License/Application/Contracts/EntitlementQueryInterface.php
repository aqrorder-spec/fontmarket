<?php

declare(strict_types=1);

namespace Modules\License\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\License\Application\DTO\EntitlementDetail;
use Modules\License\Application\DTO\EntitlementSummary;

/**
 * Cross-module read contract over buyer entitlements (License part 3 seam;
 * PRD §8.3: reads across modules go through explicit Query Contracts).
 *
 * This is the seam announced by part 1's frozen-seam note on
 * LicenseOptionQueryInterface ("part 3 will add EntitlementQuery").
 * Consumers:
 *   - License Presentation (account library, LIC-004);
 *   - the Delivery module (next wave) for STR-008 download authorization —
 *     either directly through this interface or through its own
 *     Asset-side EntitlementQueryInterface adapter (the Asset module's
 *     authorizeDownload seam delegates to an entitlement-backed read).
 *
 * Frozen surface: adding methods later is backward-compatible; changing
 * these signatures is not.
 *
 * @covers LIC-004 STR-008
 */
interface EntitlementQueryInterface
{
    /**
     * Buyer-scoped purchase library (LIC-004): bounded, deterministic
     * pagination; only the buyer's own entitlements ever surface.
     *
     * @return PageResult<EntitlementSummary>
     */
    public function listForBuyer(int $buyerId, PageRequest $page): PageResult;

    /**
     * Buyer-scoped lookup; null when absent or not owned (callers render
     * 404 semantics — never exceptions — on this read path).
     */
    public function findForBuyer(int $buyerId, int $entitlementId): ?EntitlementDetail;

    /**
     * STR-008 authorization read: the buyer's ACTIVE entitlement covering
     * exactly this asset version; null when none exists (the caller must
     * record and deny the download request).
     *
     * Match policy: snapshot asset_version_id equality ONLY (entitlement
     * expiry semantics and upgrade-to-newer-asset-version policy are TBD —
     * deliberately no invented logic here).
     */
    public function findActiveForAssetVersion(int $userId, int $assetVersionId): ?EntitlementDetail;

    /**
     * Product-scoped ACTIVE entitlement read (ADR-0026: ENG review
     * eligibility): the buyer's ACTIVE entitlement covering this product,
     * null when none exists. Verified-purchase floors (review submission)
     * MUST consume this seam — never client-claimed order ids, cart
     * contents, or pending/failed payment state (an entitlement row only
     * exists after License issuance on a paid order).
     *
     * Match policy: product_id equality + ACTIVE status only; revoked
     * entitlements do not qualify.
     */
    public function findActiveForProduct(int $userId, int $productId): ?EntitlementDetail;
}
