<?php

declare(strict_types=1);

namespace Modules\Cart\Application\Commands;

use Common\Authorization\Authorizer;
use Modules\Cart\Domain\Contracts\CartItemRepositoryInterface;
use Modules\Cart\Domain\Exceptions\CartItemNotFound;

/**
 * Remove one item from the user's cart (CHK-004; PRD §6.5).
 *
 * IDOR-safe by scoping: the item is looked up through
 * findItemWithCart(itemId, userId) — an item belonging to another user's
 * cart is indistinguishable from a missing one (CartItemNotFound; no
 * existence oracle, no cross-cart mutation).
 *
 * Authorization: ownership (IDOR) — the actor must BE the cart user.
 *
 * @covers CHK-004
 */
final class RemoveItemFromCart
{
    public function __construct(
        private readonly CartItemRepositoryInterface $items,
        private readonly Authorizer $authorizer,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor is not the cart user
     * @throws CartItemNotFound unknown item, or an item of another user's cart
     */
    public function handle(int $userId, int $itemId): void
    {
        $this->authorizer->requireOwnership($userId);

        $item = $this->items->findItemWithCart($itemId, $userId);

        if ($item === null) {
            throw CartItemNotFound::forId($itemId);
        }

        $this->items->delete($itemId);
    }
}
