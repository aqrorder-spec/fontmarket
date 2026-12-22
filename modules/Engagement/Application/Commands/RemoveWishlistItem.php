<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Contracts\AuditWriterInterface;
use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Domain\Exceptions\WishlistAccessDenied;

/**
 * Remove a product from a wishlist (PRD §6.11 ENG; ADR-0026 §7).
 *
 * Owner-only (IDOR floor against the wishlist row). Removing an absent
 * pair is a no-op (idempotent removal — the account surface must not
 * 500 on a double-clicked remove).
 *
 * @covers ENG-005
 */
final class RemoveWishlistItem
{
    public function __construct(
        private readonly WishlistRepositoryInterface $wishlists,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor is a guest or not the wishlist owner
     * @throws WishlistAccessDenied         wishlist does not exist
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

        Authorizer::forActor($actor)->requireOwnership($wishlist->ownerId);

        if (! $this->wishlists->containsProduct($wishlistId, $productId)) {
            // Idempotent removal: the pair is already absent.
            return;
        }

        $db = db_connect();
        $db->transBegin();

        try {
            $this->wishlists->removeItem($wishlistId, $productId);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('wishlist_items delete failed inside the remove transaction.');
            }

            $this->audit->record(
                'engagement.wishlist_item_removed',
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
            throw $failure;
        }
    }
}
