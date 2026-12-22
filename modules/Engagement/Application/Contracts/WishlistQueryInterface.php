<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Engagement\Application\DTO\WishlistView;

/**
 * Wishlist read contract (ENG read side; PRD §8.3 explicit query
 * seams).
 *
 * Access rules (PRD §6.11 + ADR-0026 §7): private wishlists are owner
 * reads only; public collections are readable by anonymous and
 * authenticated visitors; mutations are owner-only and never routed
 * through a query. Admin access follows the existing authorization
 * model — never a bypass here.
 *
 * @covers ENG-004 ENG-005
 */
interface WishlistQueryInterface
{
    /**
     * Owner's wishlist list (owner-scoped read).
     *
     * @return PageResult<WishlistView>
     */
    public function listForOwner(int $ownerId, PageRequest $page): PageResult;

    /**
     * Viewer-scoped single wishlist view: null when absent OR private to
     * someone else (404-equivalent semantics — existence of a private
     * collection never leaks).
     */
    public function findForViewer(int $wishlistId, ?int $viewerId): ?WishlistView;

    /**
     * Presence flag (capability rendering; the command re-checks).
     */
    public function containsProduct(int $wishlistId, int $productId): bool;
}
