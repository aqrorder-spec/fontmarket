<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Contracts\AuditWriterInterface;
use Modules\Catalog\Application\Contracts\PublishedProductQueryInterface;
use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Domain\Entities\WishlistItem;
use Modules\Engagement\Domain\Exceptions\DuplicateWishlistItem;
use Modules\Engagement\Domain\Exceptions\ProductNotWishListable;
use Modules\Engagement\Domain\Exceptions\WishlistAccessDenied;

/**
 * Add a product to a wishlist (PRD §6.11 ENG; ADR-0026 §7).
 *
 * Ownership is verified server-side against the wishlist row (IDOR —
 * owner_id is never accepted from POST data). The product must resolve
 * as published through the frozen Catalog seam
 * (findPublishedCardById) — a deleted or unavailable product can never
 * enter a wishlist and therefore never appear purchasable from one.
 * Duplicate (wishlist, product) pairs refuse loudly (UNIQUE floor).
 * The wishlist row stores the reference only — no product truth is
 * duplicated (cards resolve live at read time).
 *
 * @covers ENG-005
 */
final class AddWishlistItem
{
    public function __construct(
        private readonly WishlistRepositoryInterface $wishlists,
        private readonly PublishedProductQueryInterface $publishedProducts,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor is a guest or not the wishlist owner
     * @throws WishlistAccessDenied         wishlist does not exist
     * @throws ProductNotWishListable       product unknown or not published
     * @throws DuplicateWishlistItem        product already on the wishlist
     */
    public function handle(ActorContext $actor, int $wishlistId, int $productId): void
    {
        if ($actor->isGuest()) {
            throw AuthorizationDeniedException::forResource($actor);
        }

        $wishlist = $this->wishlists->find($wishlistId);

        if ($wishlist === null) {
            throw WishlistAccessDenied::forId($wishlistId);
        }

        // Mutations are owner-only regardless of visibility (PRD §6.11).
        Authorizer::forActor($actor)->requireOwnership($wishlist->ownerId);

        // Product floor through the Catalog seam (no product truth copied).
        if ($this->publishedProducts->findPublishedCardById($productId) === null) {
            throw ProductNotWishListable::forId($productId);
        }

        // Duplicate policy (advisory; UNIQUE(wishlist_id, product_id) is the floor).
        if ($this->wishlists->findItem($wishlistId, $productId) !== null) {
            throw DuplicateWishlistItem::forPair($wishlistId, $productId);
        }

        $item = WishlistItem::add($wishlistId, $productId);

        $db = db_connect();
        $db->transBegin();

        try {
            $this->wishlists->insertItem($item);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('wishlist_items insert failed inside the add transaction.');
            }

            $this->audit->record(
                'engagement.wishlist_item_added',
                'wishlist',
                $wishlistId,
                [
                    'product_id'     => $productId,
                    'owner_id'       => $wishlist->ownerId,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            $db->transCommit();
        } catch (\Throwable $failure) {
            $db->transRollback();

            // Race translation (concurrent add of the same pair).
            if ($this->wishlists->findItem($wishlistId, $productId) !== null) {
                throw DuplicateWishlistItem::forPair($wishlistId, $productId);
            }

            throw $failure;
        }
    }
}
