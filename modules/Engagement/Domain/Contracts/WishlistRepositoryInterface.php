<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Contracts;

use Modules\Engagement\Domain\Entities\Wishlist;
use Modules\Engagement\Domain\Entities\WishlistItem;

/**
 * Wishlist persistence contract (PRD §6.11; `wishlists` +
 * `wishlist_items`).
 *
 * Implementations: Modules\Engagement\Infrastructure\Repositories\
 * DatabaseWishlistRepository (CI4); unit lanes bind the in-memory fake
 * (Tests\Support\Engagement\InMemoryWishlistRepository).
 *
 * @covers ENG-004 ENG-005
 */
interface WishlistRepositoryInterface
{
    public function find(int $wishlistId): ?Wishlist;

    /**
     * @return list<Wishlist> owner's wishlists, newest first (bounded page)
     */
    public function listForOwner(int $ownerId, int $page, int $perPage): array;

    /** Owner wishlist total (pagination envelope). */
    public function countForOwner(int $ownerId): int;

    public function insert(Wishlist $wishlist): Wishlist;

    /**
     * Visibility/name update (UpdateWishlistVisibility; rename floor for
     * the account surface).
     */
    public function updateMeta(Wishlist $wishlist): void;

    /**
     * Item ids on one wishlist (bounded page, deterministic order) —
     * cards resolve through the Catalog seam, never here.
     *
     * @return list<WishlistItem>
     */
    public function listItems(int $wishlistId, int $page, int $perPage): array;

    /** Item total on one wishlist (pagination envelope). */
    public function countItems(int $wishlistId): int;

    /**
     * Duplicate-check advisory read (ADR-0026 §7: UNIQUE(wishlist_id,
     * product_id) is the enforcement floor).
     */
    public function findItem(int $wishlistId, int $productId): ?WishlistItem;

    public function insertItem(WishlistItem $item): WishlistItem;

    public function removeItem(int $wishlistId, int $productId): void;

    /**
     * Presence flag for capability rendering ("already wishlisted").
     */
    public function containsProduct(int $wishlistId, int $productId): bool;
}
