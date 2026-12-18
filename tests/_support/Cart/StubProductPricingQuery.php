<?php

declare(strict_types=1);

namespace Tests\Support\Cart;

use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Catalog\Application\DTO\ProductLicenseOptionSummary;

/**
 * Test double for the FROZEN Catalog module seam consumed by Cart
 * (ProductPricingQueryInterface — PRD §8.3 read contract): a per-product
 * option list so Cart command/query unit tests never depend on the Catalog
 * module's own repositories.
 *
 * activeOptionsForProduct() filters isActive — the "active options only"
 * contract of the real seam; findActiveOption() delegates to that list
 * (absent/inactive → null), matching the real seam's null contract.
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
     * Convenience fixture builder for one option summary.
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
