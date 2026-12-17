<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Entities;

use InvalidArgumentException;

/**
 * Per-product license option row (CAT-006; License part 2 table owned by
 * the Catalog module: product_license_options).
 *
 * Rows persist the product/license pairing with an optional price override
 * in integer minor units (NULL = product base price applies; the PRD fixes
 * no override semantics beyond "harga dan license option tersimpan sebagai
 * snapshot saat checkout" — the checkout-time snapshot discipline belongs
 * to the Cart/Checkout/Order modules, so this table only persists current
 * configuration).
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers CAT-006
 */
final class ProductLicenseOption
{
    private function __construct(
        public readonly ?int $id,
        public readonly int $productId,
        public readonly int $licenseTemplateId,
        public readonly ?int $priceOverrideMinor,
        public readonly bool $isDefault,
        public readonly bool $isActive,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($priceOverrideMinor !== null && $priceOverrideMinor < 0) {
            throw new InvalidArgumentException('Price override minor units must be non-negative.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            productId: (int) ($row['product_id'] ?? 0),
            licenseTemplateId: (int) ($row['license_template_id'] ?? 0),
            priceOverrideMinor: isset($row['price_override']) && $row['price_override'] !== null ? (int) $row['price_override'] : null,
            isDefault: (bool) ($row['is_default'] ?? false),
            isActive: (bool) ($row['is_active'] ?? true),
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * New option row (SetProductPricing validates the license template id
     * through the License module seam BEFORE a row is built).
     */
    public static function draft(
        int $productId,
        int $licenseTemplateId,
        ?int $priceOverrideMinor = null,
        bool $isDefault = false,
        bool $isActive = true,
    ): self {
        return new self(null, $productId, $licenseTemplateId, $priceOverrideMinor, $isDefault, $isActive, null, null);
    }

    /**
     * @return array<string, string|int|bool|null>
     */
    public function toRow(): array
    {
        return [
            'product_id'         => $this->productId,
            'license_template_id' => $this->licenseTemplateId,
            'price_override'      => $this->priceOverrideMinor,
            'is_default'          => $this->isDefault,
            'is_active'           => $this->isActive,
        ];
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
            'price_override'      => $this->priceOverrideMinor,
            'is_default'          => $this->isDefault,
            'is_active'           => $this->isActive,
        ];
    }
}
