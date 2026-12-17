<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\Entities\ProductAsset;

/**
 * Repository contract for the `product_assets` link table (PRD §10.2; Asset
 * module owns the table per PLAN.md §3 migration step 6).
 *
 * @covers STR-007
 */
interface ProductAssetRepositoryInterface
{
    /** Insert a pinned product/asset/version link; returns the stored entity. */
    public function insert(ProductAsset $link): ProductAsset;

    /** True when the same product/asset/role link already exists. */
    public function exists(int $productId, int $assetId, string $role): bool;

    /**
     * Links for one product, oldest first (Catalog read surface; the
     * Catalog module consumes this through the module's query service —
     * PRD §8.3 "baca lintas modul melalui Query/Read Contract").
     *
     * @return list<ProductAsset>
     */
    public function listByProductId(int $productId): array;
}
