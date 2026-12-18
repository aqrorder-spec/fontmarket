<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Catalog\Application\DTO\ProductLicenseOptionSummary;

/**
 * Test double for the FROZEN Catalog module pricing seam consumed by
 * Checkout at confirm time (ProductPricingQueryInterface — PRD §8.3 read
 * contract). Mirrors Tests\Support\Cart\StubProductPricingQuery (same
 * contract, Checkout lane) with an added live-price scripting surface:
 * findActiveOption() honors isActive, and the option summaries carry the
 * priceOverride/productCurrency the confirm-time re-pricing reads.
 */
final class StubProductPricingQuery implements ProductPricingQueryInterface
{
    /** @param array<int, list<ProductLicenseOptionSummary>> $optionsByProduct keyed by product id */
    public function __construct(private readonly array $optionsByProduct = [])
    {
    }

    public function activeOptionsForProduct(int $productId): array
    {
        return array_values(array_filter(
            $this->optionsByProduct[$productId] ?? [],
            static fn (ProductLicenseOptionSummary $option): bool => $option->isActive,
        ));
    }

    public function findActiveOption(int $productId, int $optionId): ?ProductLicenseOptionSummary
    {
        foreach ($this->activeOptionsForProduct($productId) as $option) {
            if ($option->id === $optionId) {
                return $option;
            }
        }

        return null;
    }

    /**
     * Convenience fixture builder for one option summary (the live-price
     * source for confirm-time re-pricing).
     *
     * @param array{id?: int, templateId?: int, name?: ?string, priceOverride?: ?int, currency?: ?string, isActive?: bool} $definition
     */
    public static function option(int $productId, array $definition = []): ProductLicenseOptionSummary
    {
        return new ProductLicenseOptionSummary(
            id: (int) ($definition['id'] ?? 21),
            productId: $productId,
            licenseTemplateId: (int) ($definition['templateId'] ?? 1),
            templateName: array_key_exists('name', $definition) ? $definition['name'] : 'Desktop License',
            priceOverrideMinor: array_key_exists('priceOverride', $definition) ? $definition['priceOverride'] : null,
            productCurrency: array_key_exists('currency', $definition) ? $definition['currency'] : 'USD',
            isDefault: (bool) ($definition['isDefault'] ?? false),
            isActive: (bool) ($definition['isActive'] ?? true),
        );
    }
}
