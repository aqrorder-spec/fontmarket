<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\Contracts\PublishedProductQueryInterface;
use Modules\Catalog\Application\DTO\ProductCard;
use Modules\Engagement\Application\Contracts\WishlistQueryInterface;
use Modules\Engagement\Application\DTO\WishlistView;
use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Domain\Enums\WishlistVisibility;

/**
 * Wishlist read side (PRD §6.11 ENG; ADR-0026 §7).
 *
 * Orchestration only — SQL lives in the repository (the
 * NoRawDbCallsInApplicationQueriesTest layering floor). Item cards
 * resolve through the frozen Catalog seam in ONE batched WHERE IN read
 * (ERN-4 discipline — never per-item fan-out); items whose product no
 * longer resolves as published render as an "unavailable" placeholder
 * card, never as purchasable product truth.
 *
 * Access rules: private wishlists are owner reads only; public
 * collections are readable by anyone (anonymous included). findForViewer
 * returns null when the wishlist is absent OR private to someone else —
 * the existence of a private collection never leaks (404 semantics).
 *
 * @covers ENG-004 ENG-005
 */
final class WishlistQuery implements WishlistQueryInterface
{
    /** Items resolved per wishlist view page (bounded, PageRequest default ceiling applies at the public route). */
    private const ITEM_PAGE_SIZE = 24;

    public function __construct(
        private readonly WishlistRepositoryInterface $wishlists,
        private readonly PublishedProductQueryInterface $publishedProducts,
    ) {
    }

    /**
     * @return PageResult<WishlistView>
     */
    public function listForOwner(int $ownerId, PageRequest $page): PageResult
    {
        $total = $this->wishlists->countForOwner($ownerId);

        $views = [];

        foreach ($this->wishlists->listForOwner($ownerId, $page->page, $page->perPage) as $wishlist) {
            $views[] = WishlistView::fromRow($wishlist->toArray(), []);
        }

        return new PageResult($views, $page->page, $page->perPage, $total);
    }

    public function findForViewer(int $wishlistId, ?int $viewerId): ?WishlistView
    {
        $wishlist = $this->wishlists->find($wishlistId);

        if ($wishlist === null || ! $wishlist->canBeViewedBy($viewerId)) {
            // Absent and not-readable are indistinguishable (404
            // semantics — a private collection's existence never leaks).
            return null;
        }

        $items    = $this->wishlists->listItems($wishlistId, 1, self::ITEM_PAGE_SIZE);
        $itemIds  = array_map(static fn ($item): int => (int) $item->productId, $items);

        // ONE batched Catalog seam read for the whole page.
        $cards = $this->publishedProducts->findPublishedCardsByIds($itemIds);

        $itemCards = [];

        foreach ($items as $item) {
            $card = $cards[$item->productId] ?? null;
            $itemCards[] = $card instanceof ProductCard
                ? $card->toArray()
                : self::unavailableCard($item->productId);
        }

        return WishlistView::fromRow($wishlist->toArray(), $itemCards);
    }

    public function containsProduct(int $wishlistId, int $productId): bool
    {
        return $this->wishlists->containsProduct($wishlistId, $productId);
    }

    /**
     * Placeholder for an item whose product no longer resolves as
     * published: visible as a stale entry to the owner, never rendered
     * as a purchasable product (ADR-0026 §7 — no product truth is
     * stored on the wishlist).
     *
     * @return array<string, mixed>
     */
    private static function unavailableCard(int $productId): array
    {
        return [
            'id'                => $productId,
            'slug'              => null,
            'display_name'      => null,
            'family_name'       => null,
            'foundry'           => null,
            'creator_id'        => null,
            'price_amount_minor' => null,
            'currency'          => null,
            'published_at'      => null,
            'available'         => false,
        ];
    }
}
