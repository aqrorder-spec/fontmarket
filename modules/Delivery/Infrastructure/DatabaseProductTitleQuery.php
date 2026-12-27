<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure;

use Modules\Delivery\Application\Contracts\ProductTitleQueryInterface;

/**
 * The database-backed product title lookup (S3-M08 / AST-S3-08): the
 * product display name joined through asset_versions ->
 * product_assets -> products (trusted, read-only; the version's own
 * product link, first match).
 *
 * @covers S3-M08
 */
final class DatabaseProductTitleQuery implements ProductTitleQueryInterface
{
    public function displayNameForVersion(int $assetVersionId): ?string
    {
        $db = db();

        $row = $db->table('asset_versions')
            ->select('products.display_name')
            ->join('product_assets', 'product_assets.asset_version_id = asset_versions.id')
            ->join('products', 'products.id = product_assets.product_id')
            ->where('asset_versions.id', $assetVersionId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row['display_name'] ?? null;
    }
}
