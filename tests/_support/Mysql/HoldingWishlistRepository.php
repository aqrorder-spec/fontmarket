<?php

declare(strict_types=1);

namespace Tests\Support\Mysql;

use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Domain\Entities\Wishlist;
use Modules\Engagement\Domain\Entities\WishlistItem;

/**
 * PM-RIDER-03 (PM4-COV-01 f): a read-holding decorator over the REAL
 * wishlist repository — the deterministic race coordinator for the
 * wishlist_items UNIQUE(wishlist_id, product_id) lane (the
 * HoldingReviewRepository pattern). After the configured read answers,
 * the child announces its OWN marker and waits for its PEER's marker, so
 * both writers provably hold the same FREE pre-check answer before
 * either writes:
 *
 *   findItem — AddWishlistItem's advisory duplicate pre-check (hold only
 *              on the FREE answer: a taken slot never reaches the race).
 */
final class HoldingWishlistRepository implements WishlistRepositoryInterface
{
    public function __construct(
        private readonly WishlistRepositoryInterface $inner,
        private readonly string $ownMarker,
        private readonly string $peerMarker,
        private readonly int $holdMs = 10_000,
    ) {
    }

    public function find(int $wishlistId): ?Wishlist
    {
        return $this->inner->find($wishlistId);
    }

    public function listForOwner(int $ownerId, int $page, int $perPage): array
    {
        return $this->inner->listForOwner($ownerId, $page, $perPage);
    }

    public function countForOwner(int $ownerId): int
    {
        return $this->inner->countForOwner($ownerId);
    }

    public function insert(Wishlist $wishlist): Wishlist
    {
        return $this->inner->insert($wishlist);
    }

    public function updateMeta(Wishlist $wishlist): void
    {
        $this->inner->updateMeta($wishlist);
    }

    public function listItems(int $wishlistId, int $page, int $perPage): array
    {
        return $this->inner->listItems($wishlistId, $page, $perPage);
    }

    public function countItems(int $wishlistId): int
    {
        return $this->inner->countItems($wishlistId);
    }

    public function findItem(int $wishlistId, int $productId): ?WishlistItem
    {
        $row = $this->inner->findItem($wishlistId, $productId);

        if ($row === null) {
            $this->hold();
        }

        return $row;
    }

    public function insertItem(WishlistItem $item): WishlistItem
    {
        return $this->inner->insertItem($item);
    }

    public function removeItem(int $wishlistId, int $productId): void
    {
        $this->inner->removeItem($wishlistId, $productId);
    }

    public function containsProduct(int $wishlistId, int $productId): bool
    {
        return $this->inner->containsProduct($wishlistId, $productId);
    }

    private function hold(): void
    {
        touch($this->ownMarker);

        $deadline = microtime(true) + $this->holdMs / 1000;

        while (! file_exists($this->peerMarker) && microtime(true) < $deadline) {
            clearstatcache();
            usleep(20_000);
        }
    }
}
