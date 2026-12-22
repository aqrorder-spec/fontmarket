<?php

declare(strict_types=1);

namespace Tests\Support\Engagement;

use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Domain\Entities\Wishlist;
use Modules\Engagement\Domain\Entities\WishlistItem;

/**
 * In-memory persistence fake for the Engagement module unit lane: full
 * wishlist repository surface over two arrays. The unique
 * (wishlist, product) item policy is enforced HERE too (ADR-0026 §7).
 */
final class InMemoryWishlistRepository implements WishlistRepositoryInterface
{
    /** @var list<array<string, mixed>> wishlist rows */
    public array $wishlists = [];

    /** @var list<array<string, mixed>> item rows */
    public array $items = [];

    private int $nextWishlistId = 1;

    private int $nextItemId = 1;

    public function find(int $wishlistId): ?Wishlist
    {
        foreach ($this->wishlists as $row) {
            if ((int) $row['id'] === $wishlistId) {
                return Wishlist::fromRow($row);
            }
        }

        return null;
    }

    public function listForOwner(int $ownerId, int $page, int $perPage): array
    {
        $matching = [];

        foreach ($this->wishlists as $row) {
            if ((int) $row['owner_id'] === $ownerId) {
                $matching[] = Wishlist::fromRow($row);
            }
        }

        $newestFirst = array_reverse($matching);

        return array_slice($newestFirst, ($page - 1) * $perPage, $perPage);
    }

    public function countForOwner(int $ownerId): int
    {
        $count = 0;

        foreach ($this->wishlists as $row) {
            if ((int) $row['owner_id'] === $ownerId) {
                $count++;
            }
        }

        return $count;
    }

    public function insert(Wishlist $wishlist): Wishlist
    {
        $row               = $wishlist->toInsertRow();
        $row['id']         = $this->nextWishlistId++;
        $row['created_at'] = '2026-12-23 10:00:00';
        $row['updated_at'] = '2026-12-23 10:00:00';

        $this->wishlists[] = $row;

        return Wishlist::fromRow($row);
    }

    public function updateMeta(Wishlist $wishlist): void
    {
        foreach ($this->wishlists as $index => $row) {
            if ((int) $row['id'] === (int) $wishlist->id) {
                $this->wishlists[$index] = array_merge($row, [
                    'name'       => $wishlist->name,
                    'visibility' => $wishlist->visibility->value,
                    'updated_at' => '2026-12-23 11:00:00',
                ]);

                return;
            }
        }
    }

    public function listItems(int $wishlistId, int $page, int $perPage): array
    {
        $matching = [];

        foreach ($this->items as $row) {
            if ((int) $row['wishlist_id'] === $wishlistId) {
                $matching[] = WishlistItem::fromRow($row);
            }
        }

        $newestFirst = array_reverse($matching);

        return array_slice($newestFirst, ($page - 1) * $perPage, $perPage);
    }

    public function countItems(int $wishlistId): int
    {
        return count($this->listItems($wishlistId, 1, PHP_INT_MAX));
    }

    public function findItem(int $wishlistId, int $productId): ?WishlistItem
    {
        foreach ($this->items as $row) {
            if ((int) $row['wishlist_id'] === $wishlistId && (int) $row['product_id'] === $productId) {
                return WishlistItem::fromRow($row);
            }
        }

        return null;
    }

    public function insertItem(WishlistItem $item): WishlistItem
    {
        if ($this->findItem((int) $item->wishlistId, (int) $item->productId) !== null) {
            // Mirror the UNIQUE(wishlist_id, product_id) constraint failure.
            throw new \RuntimeException('wishlist_items insert failed (constraint or driver error).');
        }

        $row               = $item->toInsertRow();
        $row['id']         = $this->nextItemId++;
        $row['created_at'] = '2026-12-23 10:00:00';

        $this->items[] = $row;

        return WishlistItem::fromRow($row);
    }

    public function removeItem(int $wishlistId, int $productId): void
    {
        $this->items = array_values(array_filter(
            $this->items,
            static fn (array $row): bool => ! ((int) $row['wishlist_id'] === $wishlistId
                && (int) $row['product_id'] === $productId),
        ));
    }

    public function containsProduct(int $wishlistId, int $productId): bool
    {
        return $this->findItem($wishlistId, $productId) !== null;
    }
}
