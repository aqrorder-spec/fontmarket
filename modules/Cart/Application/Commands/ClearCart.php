<?php

declare(strict_types=1);

namespace Modules\Cart\Application\Commands;

use Common\Authorization\Authorizer;
use Modules\Cart\Domain\Contracts\CartItemRepositoryInterface;
use Modules\Cart\Domain\Contracts\CartRepositoryInterface;

/**
 * Empty the user's cart (CHK-004; PRD §6.5): every item row is deleted and
 * the cart's resolved currency resets (an emptied cart has no currency —
 * the next first item resolves it again).
 *
 * Idempotent: clearing when the user has no cart (or an already-empty cart)
 * is a silent no-op, so repeated calls and double submits are safe.
 *
 * Authorization: ownership (IDOR) — the actor must BE the cart user.
 *
 * @covers CHK-004
 */
final class ClearCart
{
    public function __construct(
        private readonly CartRepositoryInterface $carts,
        private readonly CartItemRepositoryInterface $items,
        private readonly Authorizer $authorizer,
    ) {
    }

    /**
     * @throws \Common\Authorization\AuthorizationDeniedException actor is not the cart user
     */
    public function handle(int $userId): void
    {
        $this->authorizer->requireOwnership($userId);

        $cart = $this->carts->findForUser($userId);

        if ($cart === null || $cart->id === null) {
            // No cart yet — nothing to clear (idempotent no-op).
            return;
        }

        $this->items->deleteForCart((int) $cart->id);
    }
}
