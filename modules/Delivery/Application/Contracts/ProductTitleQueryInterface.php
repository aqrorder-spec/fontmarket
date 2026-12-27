<?php

declare(strict_types=1);

namespace Modules\Delivery\Application\Contracts;

/**
 * Trusted product metadata lookup for the buyer download filename
 * (S3-M08 / AST-S3-08): the product display name joined through
 * asset_versions -> product_assets -> products. Read-only, no secrets.
 *
 * @covers S3-M08
 */
interface ProductTitleQueryInterface
{
    /** The product display name for the version's product, when linked; null otherwise. */
    public function displayNameForVersion(int $assetVersionId): ?string;
}
