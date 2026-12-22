<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Entities;

use InvalidArgumentException;

/**
 * WishlistItem value row (PRD §6.11 ENG; `wishlist_items` row; ADR-0026 §7).
 *
 * Carries ONLY the (wishlist_id, product_id) reference — no product
 * truth (price, name, status) is ever duplicated here; cards resolve
 * live through the Catalog PublishedProductQueryInterface seam so a
 * deleted or unpublished product can never appear purchasable from a
 * wishlist. Duplicates are prevented by the table's
 * UNIQUE(wishlist_id, product_id) constraint.
 *
 * @covers ENG-005
 */
final class WishlistItem
{
    private function __construct(
        public readonly ?int $id,
        public readonly int $wishlistId,
        public readonly int $productId,
        public readonly ?string $createdAt,
    ) {
        if ($wishlistId < 1 || $productId < 1) {
            throw new InvalidArgumentException('Wishlist item wishlist and product ids must be positive.');
        }
    }

    /**
     * Owner add path — the wishlist ownership and the product published
     * floors are validated by the AddWishlistItem use case (the entity
     * carries the row shape only).
     */
    public static function add(int $wishlistId, int $productId): self
    {
        return new self(null, $wishlistId, $productId, null);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: isset($row['id']) ? (int) $row['id'] : null,
            wishlistId: (int) ($row['wishlist_id'] ?? 0),
            productId: (int) ($row['product_id'] ?? 0),
            createdAt: $row['created_at'] ?? null,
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
     * Insert row for the persistence layer.
     *
     * @return array<string, mixed>
     */
    public function toInsertRow(): array
    {
        return [
            'wishlist_id' => $this->wishlistId,
            'product_id'  => $this->productId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id'          => $this->id,
            'wishlist_id' => $this->wishlistId,
            'product_id'  => $this->productId,
            'created_at'  => $this->createdAt,
        ];
    }
}
