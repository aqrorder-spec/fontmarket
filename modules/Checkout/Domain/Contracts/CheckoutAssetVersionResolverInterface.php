<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Contracts;

/**
 * Asset-version resolution seam for the checkout snapshot (CHK-003;
 * STR-007 fulfillment pin): the id of the product's CURRENT ready master
 * asset version, resolved through the frozen Asset module repository
 * seams at confirm time.
 *
 * Implementations: Modules\Checkout\Infrastructure\
 * CheckoutAssetVersionResolver; tests bind a stub.
 *
 * @covers CHK-003
 */
interface CheckoutAssetVersionResolverInterface
{
    /**
     * Current ready master asset-version id for the product; null when
     * the product has no master link, no promoted current version, or the
     * current version is not ready (an unfulfillable-but-purchasable line
     * — fulfillment reconciles it later; PRD §10.7 order_items allows
     * NULL asset_version_id).
     */
    public function resolveMasterVersionId(int $productId): ?int;
}
