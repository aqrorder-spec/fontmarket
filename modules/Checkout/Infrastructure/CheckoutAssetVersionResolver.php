<?php

declare(strict_types=1);

namespace Modules\Checkout\Infrastructure;

use Modules\Asset\Domain\Contracts\AssetRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Contracts\ProductAssetRepositoryInterface;
use Modules\Checkout\Domain\Contracts\CheckoutAssetVersionResolverInterface;

/**
 * Asset-version resolver for the checkout snapshot (CHK-003; STR-007):
 * the product's CURRENT ready master asset version, resolved through the
 * frozen Asset module repository seams (Modules\Asset\Config\Services
 * factories productAssetRepository / assetRepository /
 * assetVersionRepository — prior-wave module, resolved lazily inside the
 * Config\Services factory, never at registration time).
 *
 * Resolution chain (single reconciliation point — PRD §8.3 discipline:
 * the Asset module owns the role vocabulary and the version machine):
 *   1. ProductAssetRepositoryInterface::listByProductId — the product's
 *      link rows; the 'master' role link is the paid font binary
 *      (AssetRules: cover|preview|master...; role vocabulary PRD-silent,
 *      'master' is the fulfillment-relevant role).
 *   2. AssetRepositoryInterface::findById(link->assetId) — the linked
 *      asset; its currentVersionId pointer targets the promoted version
 *      (set only once a version reached 'ready' — the Asset module
 *      guarantees the pointer never targets a non-ready version).
 *   3. AssetVersionRepositoryInterface::findById(currentVersionId) —
 *      readiness re-verified live (isReady()); a version that is somehow
 *      not ready yields null (an unfulfillable-but-purchasable line —
 *      order_items.asset_version_id is nullable, PRD §10.7).
 *
 * NOTE (single reconciliation): the product_assets link row itself pins
 * an EXACT asset_version_id at attach time; this resolver deliberately
 * follows the asset's CURRENT promoted version instead (the fulfillment
 * side serves what the asset promotes today) — the deliberate divergence
 * is documented here as the reconciliation point with the Asset module
 * (DEL-001 strategy TBD; revisit when the Delivery module lands).
 *
 * @covers CHK-003
 */
final class CheckoutAssetVersionResolver implements CheckoutAssetVersionResolverInterface
{
    /** Fulfillment-relevant product-asset role (Asset module vocabulary). */
    private const ROLE_MASTER = 'master';

    public function __construct(
        private readonly ProductAssetRepositoryInterface $productAssets,
        private readonly AssetRepositoryInterface $assets,
        private readonly AssetVersionRepositoryInterface $assetVersions,
    ) {
    }

    public function resolveMasterVersionId(int $productId): ?int
    {
        foreach ($this->productAssets->listByProductId($productId) as $link) {
            if ($link->role !== self::ROLE_MASTER) {
                continue;
            }

            $asset = $this->assets->findById($link->assetId);

            if ($asset === null || $asset->currentVersionId === null) {
                return null;
            }

            $version = $this->assetVersions->findById($asset->currentVersionId);

            return $version !== null && $version->isReady()
                ? (int) $version->id
                : null;
        }

        return null;
    }
}
