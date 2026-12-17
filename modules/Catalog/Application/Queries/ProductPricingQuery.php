<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Catalog\Application\DTO\ProductLicenseOptionSummary;
use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;

/**
 * Read side over per-product license options + price configuration
 * (CAT-006). Implements the frozen cross-module ProductPricingQueryInterface
 * seam (Cart/Checkout/Order consume it later for CHK-001 validation and
 * checkout-time snapshot building — server-side truth only, FRONTEND-DATA-01).
 *
 * Read-only; no authorization gate (module-internal + cross-module read
 * contract per PRD §8.3 — callers own their authorization semantics).
 *
 * @covers CAT-006
 */
final class ProductPricingQuery implements ProductPricingQueryInterface
{
    public function __construct(
        private readonly ProductLicenseOptionRepositoryInterface $options,
        private readonly ProductRepositoryInterface $products,
    ) {
    }

    public function activeOptionsForProduct(int $productId): array
    {
        $product = $this->products->findById($productId);

        return array_map(
            fn (ProductLicenseOption $option): ProductLicenseOptionSummary
                => ProductLicenseOptionSummary::fromRow($option->toArray() + [
                    'product_currency' => $product?->currency,
                ]),
            $this->options->listByProduct($productId, true),
        );
    }

    public function findActiveOption(int $productId, int $optionId): ?ProductLicenseOptionSummary
    {
        $option = $this->options->findByIdForProduct($productId, $optionId);

        if ($option === null || ! $option->isActive) {
            return null;
        }

        $product = $this->products->findById($productId);

        return ProductLicenseOptionSummary::fromRow(
            $option->toArray() + ['product_currency' => $product?->currency],
        );
    }
}
