<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Contracts\AuditWriterInterface;
use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Domain\Enums\WishlistVisibility;
use Modules\Engagement\Domain\Exceptions\WishlistAccessDenied;

/**
 * Switch a wishlist's visibility (PRD §6.11: "kecuali dibuka sebagai
 * public collection"; ADR-0026 §7).
 *
 * Owner-only (IDOR floor). PRIVATE -> PUBLIC opens the collection to
 * anonymous readers; PUBLIC -> PRIVATE re-closes it (subsequent
 * non-owner reads return 404 semantics — the policy is applied at read
 * time, never cached at share time). Every switch is audited.
 *
 * @covers ENG-004
 */
final class UpdateWishlistVisibility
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
    public function handle(ActorContext $actor, int $wishlistId, WishlistVisibility $visibility): void
    {
        if ($actor->isGuest()) {
            throw AuthorizationDeniedException::forResource($actor);
        }

        $wishlist = $this->wishlists->find($wishlistId);

        if ($wishlist === null) {
            throw WishlistAccessDenied::forId($wishlistId);
        }

        Authorizer::forActor($actor)->requireOwnership($wishlist->ownerId);

        if ($wishlist->visibility === $visibility) {
            // Idempotent switch: the visibility is already the target.
            return;
        }

        $updated = $wishlist->withVisibility($visibility);

        $db = db_connect();
        $db->transBegin();

        try {
            $this->wishlists->updateMeta($updated);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('wishlists visibility update failed inside the switch transaction.');
            }

            $this->audit->record(
                'engagement.wishlist_visibility_changed',
                'wishlist',
                $wishlistId,
                [
                    'from_visibility' => $wishlist->visibility->value,
                    'to_visibility'   => $visibility->value,
                    'owner_id'        => $wishlist->ownerId,
                    'correlation_id'  => $actor->correlationId,
                ],
            );

            $db->transCommit();
        } catch (\Throwable $failure) {
            $db->transRollback();
            throw $failure;
        }
    }
}
