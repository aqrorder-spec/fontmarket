<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\DTO;

/**
 * Readonly summary of one per-product license option, exposed through the
 * cross-module ProductPricingQueryInterface seam (CAT-006; consumed later by
 * Cart/Checkout when building snapshots — order-time snapshot discipline is
 * theirs, this is the current-configuration read).
 *
 * @covers CAT-006
 */
final class ProductLicenseOptionSummary
{
    public function __construct(
        public readonly int $id,
        public readonly int $productId,
        public readonly int $licenseTemplateId,
        public readonly ?string $templateName,
        public readonly ?int $priceOverrideMinor,
        public readonly ?string $productCurrency,
        public readonly bool $isDefault,
        public readonly bool $isActive,
    ) {
    }

    /**
     * Row shape: product_license_options projection, optionally joined with
     * the product currency and the template name (resolved through the
     * License module seam by the query service).
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) ($row['id'] ?? 0),
            (int) ($row['product_id'] ?? 0),
            (int) ($row['license_template_id'] ?? 0),
            isset($row['template_name']) && $row['template_name'] !== null ? (string) $row['template_name'] : null,
            isset($row['price_override']) && $row['price_override'] !== null ? (int) $row['price_override'] : null,
            isset($row['product_currency']) && $row['product_currency'] !== null ? (string) $row['product_currency'] : null,
            (bool) ($row['is_default'] ?? false),
            (bool) ($row['is_active'] ?? true),
        );
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'                  => $this->id,
            'product_id'          => $this->productId,
            'license_template_id' => $this->licenseTemplateId,
            'template_name'       => $this->templateName,
            'price_override'      => $this->priceOverrideMinor,
            'product_currency'    => $this->productCurrency,
            'is_default'          => $this->isDefault,
            'is_active'           => $this->isActive,
        ];
    }
}
