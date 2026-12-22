<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Contracts\AuditWriterInterface;
use Modules\Engagement\Domain\Contracts\WishlistRepositoryInterface;
use Modules\Engagement\Domain\Entities\Wishlist;

/**
 * Create a wishlist (PRD §6.11 ENG; ADR-0026 §7).
 *
 * ownerId comes from the authenticated actor — never a client field.
 * Default visibility is PRIVATE (the entity's floor); the account
 * surface may switch it later via UpdateWishlistVisibility.
 *
 * @covers ENG-004
 */
final class CreateWishlist
{
    public function __construct(
        private readonly WishlistRepositoryInterface $wishlists,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor is a guest
     * @throws \InvalidArgumentException    name shape invalid
     *
     * @return int created wishlist id
     */
    public function handle(ActorContext $actor, string $name): int
    {
        if ($actor->isGuest()) {
            throw AuthorizationDeniedException::forResource($actor);
        }

        $wishlist = Wishlist::create((int) $actor->userId, $name);

        $db = db_connect();
        $db->transBegin();

        try {
            $stored = $this->wishlists->insert($wishlist);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('wishlists insert failed inside the create transaction.');
            }

            $this->audit->record(
                'engagement.wishlist_created',
                'wishlist',
                (int) $stored->id,
                [
                    'owner_id'       => (int) $actor->userId,
                    'visibility'     => $stored->visibility->value,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            $db->transCommit();

            return (int) $stored->id;
        } catch (\Throwable $failure) {
            $db->transRollback();
            throw $failure;
        }
    }
}
