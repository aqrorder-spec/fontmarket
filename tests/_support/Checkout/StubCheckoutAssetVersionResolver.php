<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Checkout\Domain\Contracts\CheckoutAssetVersionResolverInterface;

/**
 * Test double for the Checkout asset-version resolver (module-local seam
 * over the frozen Asset repository seams): a scripted product id ->
 * ready-master-version map (absent products resolve to null, matching the
 * real resolver's no-master contract).
 */
final class StubCheckoutAssetVersionResolver implements CheckoutAssetVersionResolverInterface
{
    /** @param array<int, int|null> $versionByProduct product id => version id|null */
    public function __construct(private readonly array $versionByProduct)
    {
    }

    public function resolveMasterVersionId(int $productId): ?int
    {
        return array_key_exists($productId, $this->versionByProduct)
            ? $this->versionByProduct[$productId]
            : null;
    }
}
