<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

use Modules\Catalog\Domain\Entities\ProductLicenseOption;

/**
 * Product license option persistence contract (CAT-006; License part 2
 * table product_license_options — owned by Catalog).
 *
 * Template ids are validated through the License module seam
 * (LicenseOptionQueryInterface) BEFORE rows are persisted; this repository
 * never reads license_templates directly (PRD §8.3).
 *
 * Implementations: Modules\Catalog\Infrastructure\Repositories\ProductLicenseOptionRepository.
 */
interface ProductLicenseOptionRepositoryInterface
{
    /**
     * Replace the product's option rows with the given set (delete + insert
     * inside the caller's transaction). Current-configuration semantics:
     * the checkout-time snapshot discipline belongs to Cart/Checkout/Order.
     *
     * @param list<ProductLicenseOption> $options
     */
    public function replaceForProduct(int $productId, array $options): void;

    /**
     * Option rows for one product (all rows by default; active-only when
     * $activeOnly — buyers only ever see active options).
     *
     * @return list<ProductLicenseOption>
     */
    public function listByProduct(int $productId, bool $activeOnly = false): array;

    /** One option row by id, scoped to the product; null when absent. */
    public function findByIdForProduct(int $productId, int $optionId): ?ProductLicenseOption;
}
