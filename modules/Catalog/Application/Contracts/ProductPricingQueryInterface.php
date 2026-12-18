<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Contracts;

use Modules\Catalog\Application\DTO\ProductLicenseOptionSummary;

/**
 * Cross-module read contract over per-product license options and price
 * configuration (CAT-006; REA-MAP §3 "ProductPricingQuery"). Consumers: the
 * future Cart/Checkout/Order modules when they validate products and build
 * their checkout-time snapshots (CHK-001/CHK-002 — server-side truth; this
 * seam is the current-configuration source).
 *
 * FROZEN SEAM: adding methods later is backward-compatible; changing these
 * signatures is not.
 */
interface ProductPricingQueryInterface
{
    /**
     * Active option rows for a product, ordered deterministically.
     *
     * @return list<ProductLicenseOptionSummary>
     */
    public function activeOptionsForProduct(int $productId): array;

    /**
     * One active option by id scoped to the product; null when absent or
     * inactive (callers render 404-ish behavior on the read path).
     */
    public function findActiveOption(int $productId, int $optionId): ?ProductLicenseOptionSummary;
}
