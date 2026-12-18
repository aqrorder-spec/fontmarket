<?php

declare(strict_types=1);

namespace Modules\Cart\Application\Commands;

use Common\Authorization\Authorizer;
use Modules\Cart\Config\CartRules;
use Modules\Cart\Domain\Contracts\CartItemRepositoryInterface;
use Modules\Cart\Domain\Exceptions\CartItemNotFound;
use Modules\Cart\Domain\Exceptions\QuantityOutOfRange;

/**
 * Change one cart item's quantity (CHK-003/CHK-004; PRD §6.5): 1..99
 * updates the row; 0 deletes it (the explicit delete signal — never a
 * stored value). Every quantity floor is enforced here so the
 * presentation validation and the domain can never drift.
 *
 * IDOR-safe by scoping: the item is looked up through
 * findItemWithCart(itemId, userId) — an item belonging to another user's
 * cart is indistinguishable from a missing one (CartItemNotFound; no
 * existence oracle).
 *
 * Authorization: ownership (IDOR) — the actor must BE the cart user.
 *
 * @covers CHK-003 CHK-004
 */
final class UpdateItemQuantity
{
    public function __construct(
        private readonly CartItemRepositoryInterface $items,
        private readonly Authorizer $authorizer,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor is not the cart user
     * @throws QuantityOutOfRange quantity negative or above the cap (0 is allowed: delete)
     * @throws CartItemNotFound   unknown item, or an item of another user's cart
     */
    public function handle(int $userId, int $itemId, int $quantity): void
    {
        $this->authorizer->requireOwnership($userId);

        if ($quantity < 0 || $quantity > CartRules::QUANTITY_MAX) {
            throw QuantityOutOfRange::forValue($quantity, 0, CartRules::QUANTITY_MAX);
        }

        $item = $this->items->findItemWithCart($itemId, $userId);

        if ($item === null) {
            throw CartItemNotFound::forId($itemId);
        }

        if ($quantity === 0) {
            // 0 is the delete signal (CHK-003): remove the row entirely.
            $this->items->delete($itemId);

            return;
        }

        $this->items->updateQuantity($itemId, $quantity);
    }
}
