<?php

declare(strict_types=1);

namespace Modules\Engagement\Infrastructure\Repositories;

use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Domain\Entities\Wishlist;
use Modules\Engagement\Domain\Entities\WishlistItem;
use Modules\Engagement\Infrastructure\Models\WishlistItemModel;
use Modules\Engagement\Infrastructure\Models\WishlistModel;

/**
 * CI4 implementation of the wishlist repository (PRD §6.11;
 * ENG-004/005).
 *
 * Reads use explicit column projections with deterministic ordering;
 * writes are insert (create/add) and updateMeta (visibility switch) —
 * item removal is a bounded DELETE on the value table (no moderation
 * evidence lives there; the product reference itself is the only
 * content).
 *
 * @covers ENG-004 ENG-005
 */
final class DatabaseWishlistRepository implements WishlistRepositoryInterface
{
    public function __construct(
        private readonly WishlistModel $wishlists,
        private readonly WishlistItemModel $items,
    ) {
    }

    public function find(int $wishlistId): ?Wishlist
    {
        /** @var Wishlist|null $wishlist entity via model returnType + reconstruct() seam */
        $wishlist = $this->wishlists->find($wishlistId);

        return $wishlist instanceof Wishlist ? $wishlist : null;
    }

    public function listForOwner(int $ownerId, int $page, int $perPage): array
    {
        $rows = $this->wishlists->builder()
            ->select('id, owner_id, name, visibility, created_at, updated_at')
            ->where('owner_id', $ownerId)
            ->orderBy('id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): Wishlist => Wishlist::fromRow($row), $rows);
    }

    public function countForOwner(int $ownerId): int
    {
        return (int) $this->wishlists->builder()
            ->where('owner_id', $ownerId)
            ->countAllResults();
    }

    public function insert(Wishlist $wishlist): Wishlist
    {
        $this->wishlists->insert($wishlist->toInsertRow());

        $wishlistId = (int) $this->wishlists->getInsertID();

        if ($wishlistId <= 0) {
            throw new \RuntimeException('wishlists insert failed (constraint or driver error).');
        }

        $stored = $this->find($wishlistId);

        if ($stored === null) {
            throw new \RuntimeException(sprintf('Wishlist #%d was not readable after insert.', $wishlistId));
        }

        return $stored;
    }

    public function updateMeta(Wishlist $wishlist): void
    {
        $this->wishlists->update((int) $wishlist->id, [
            'name'       => $wishlist->name,
            'visibility' => $wishlist->visibility->value,
        ]);
    }

    public function listItems(int $wishlistId, int $page, int $perPage): array
    {
        $rows = $this->items->builder()
            ->select('id, wishlist_id, product_id, created_at')
            ->where('wishlist_id', $wishlistId)
            ->orderBy('id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();

        return array_map(static fn (array $row): WishlistItem => WishlistItem::fromRow($row), $rows);
    }

    public function countItems(int $wishlistId): int
    {
        return (int) $this->items->builder()
            ->where('wishlist_id', $wishlistId)
            ->countAllResults();
    }

    public function findItem(int $wishlistId, int $productId): ?WishlistItem
    {
        $row = $this->items->builder()
            ->select('id, wishlist_id, product_id, created_at')
            ->where('wishlist_id', $wishlistId)
            ->where('product_id', $productId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : WishlistItem::fromRow($row);
    }

    public function insertItem(WishlistItem $item): WishlistItem
    {
        $this->items->insert($item->toInsertRow());

        $itemId = (int) $this->items->getInsertID();

        if ($itemId <= 0) {
            throw new \RuntimeException('wishlist_items insert failed (constraint or driver error).');
        }

        $stored = $this->findItem((int) $item->wishlistId, (int) $item->productId);

        if ($stored === null) {
            throw new \RuntimeException(sprintf('Wishlist item #%d was not readable after insert.', $itemId));
        }

        return $stored;
    }

    public function removeItem(int $wishlistId, int $productId): void
    {
        // The UNIQUE(wishlist_id, product_id) constraint guarantees at
        // most one matching row — a plain conditional DELETE (no LIMIT,
        // which is not portable across the SQLite test lane and MySQL).
        $this->items->builder()
            ->where('wishlist_id', $wishlistId)
            ->where('product_id', $productId)
            ->delete();
    }

    public function containsProduct(int $wishlistId, int $productId): bool
    {
        return $this->items->builder()
            ->where('wishlist_id', $wishlistId)
            ->where('product_id', $productId)
            ->countAllResults() > 0;
    }
}
