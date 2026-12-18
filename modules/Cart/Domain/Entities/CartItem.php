<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Entities;

use InvalidArgumentException;

/**
 * Cart item row (CHK-001..005; PRD §6.5 cart_items): product + license
 * option identifiers and a quantity — nothing else. Uniqueness is
 * (cart, product, license option) so re-adding merges quantities.
 *
 * Deliberately price-free (CHK-002): unit prices/line totals are resolved
 * LIVE through the Catalog pricing seam on every read; a stored price would
 * be a stale-price hazard. Quantities are 1..99 at the use-case level; the
 * entity floor asserts a positive integer (0 is a delete, never a row).
 *
 * Pure PHP (no CI4 dependencies) per ARCHITECTURE.md Domain layering.
 *
 * @covers CHK-001 CHK-002 CHK-003
 */
final class CartItem
{
    private function __construct(
        public readonly ?int $id,
        public readonly int $cartId,
        public readonly int $productId,
        public readonly int $licenseOptionId,
        public readonly int $quantity,
        public readonly ?string $createdAt,
        public readonly ?string $updatedAt,
    ) {
        if ($quantity < 1) {
            throw new InvalidArgumentException('Cart item quantity must be a positive integer.');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            cartId: (int) ($row['cart_id'] ?? 0),
            productId: (int) ($row['product_id'] ?? 0),
            licenseOptionId: (int) ($row['license_option_id'] ?? 0),
            quantity: (int) ($row['quantity'] ?? 1),
            createdAt: isset($row['created_at']) && $row['created_at'] !== null ? (string) $row['created_at'] : null,
            updatedAt: isset($row['updated_at']) && $row['updated_at'] !== null ? (string) $row['updated_at'] : null,
        );
    }

    /**
     * CI4 4.7 DataConverter rehydration target (ProductsModel pattern).
     *
     * @param array<string, mixed> $row
     */
    public static function reconstruct(array $row): self
    {
        return self::fromRow($row);
    }

    /**
     * New item row (parent cart id always known at insert time).
     */
    public static function draft(int $cartId, int $productId, int $licenseOptionId, int $quantity): self
    {
        return new self(null, $cartId, $productId, $licenseOptionId, $quantity, null, null);
    }

    /**
     * @return array<string, string|int|null> persistence row (id omitted: AI)
     */
    public function toRow(): array
    {
        return [
            'cart_id'            => $this->cartId,
            'product_id'        => $this->productId,
            'license_option_id' => $this->licenseOptionId,
            'quantity'          => $this->quantity,
        ];
    }

    /**
     * @return array<string, mixed> ViewModel-safe payload
     */
    public function toArray(): array
    {
        return [
            'id'                 => $this->id,
            'cart_id'            => $this->cartId,
            'product_id'         => $this->productId,
            'license_option_id'  => $this->licenseOptionId,
            'quantity'           => $this->quantity,
            'created_at'         => $this->createdAt,
            'updated_at'         => $this->updatedAt,
        ];
    }
}
