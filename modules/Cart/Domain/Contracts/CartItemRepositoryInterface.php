<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Contracts;

use Modules\Cart\Domain\Entities\CartItem;

/**
 * Cart item persistence contract (CHK-001..006; PRD §6.5).
 *
 * Item rows are (cart, product, license option) + quantity — price-free by
 * design (CHK-002: unit prices are resolved LIVE through the Catalog pricing
 * seam on every read; nothing money-shaped is stored).
 *
 * Implementations (CI4 `DatabaseCartItemRepository`; test lane
 * `Tests\Support\Cart\InMemoryCartItemRepository`) own two cross-cutting
 * invariant keepers INSIDE the same transaction as every item write:
 *   - the parent cart's updated_at is refreshed (TTL clock — a busy cart is
 *     never "old"; CHK-006);
 *   - the cart's resolved currency resets when the cart becomes empty (the
 *     next first item resolves it again).
 *
 * IDOR floor: `findItemWithCart` joins the owning cart and filters by user
 * id, so an item belonging to another user's cart is indistinguishable from
 * a missing one (no existence oracle). All other methods address rows by
 * cart/item id ONLY from command paths that already proved ownership.
 *
 * @covers CHK-003 CHK-004 CHK-006
 */
interface CartItemRepositoryInterface
{
    /**
     * IDOR-scoped lookup: the item joined to the owning cart and filtered by
     * user id; null when the item does not exist OR belongs to another
     * user's cart (callers raise CartItemNotFound — never a leak).
     */
    public function findItemWithCart(int $itemId, int $userId): ?CartItem;

    /**
     * All items of one cart, deterministic order (id ASC).
     *
     * @return list<CartItem>
     */
    public function listForCart(int $cartId): array;

    /**
     * Insert a fresh item row; returns the new item id.
     */
    public function insert(CartItem $item): int;

    /**
     * Add-or-merge semantics for the (cart, product, license option) triple:
     * an absent triple inserts with $quantity; an existing one sums
     * quantities SATURATING at $cap (CartRules::QUANTITY_MAX). Returns the
     * affected item id either way.
     */
    public function upsertQuantity(int $cartId, int $productId, int $licenseOptionId, int $quantity, int $cap): int;

    /**
     * Direct quantity write for an existing row (command path pre-verifies
     * ownership + bounds; 0-quantity deletes are handled by delete()).
     */
    public function updateQuantity(int $itemId, int $quantity): void;

    /** Delete one item row (command path pre-verified ownership). */
    public function delete(int $itemId): void;

    /**
     * Delete every item of a cart (ClearCart); returns the number of rows
     * deleted. Implementations reset the emptied cart's currency.
     */
    public function deleteForCart(int $cartId): int;

    /** Number of items in one cart (count-only projection). */
    public function countForCart(int $cartId): int;
}
