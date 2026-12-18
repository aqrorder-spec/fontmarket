<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Exceptions;

use RuntimeException;

/**
 * Cart item row absent — or not visible to the requesting user's cart
 * (IDOR-safe scope: an item owned by another user's cart is
 * indistinguishable from a missing one; 404-ish semantics, never a leak).
 *
 * @covers CHK-004
 */
final class CartItemNotFound extends RuntimeException
{
    public static function forId(int $itemId): self
    {
        return new self(sprintf('Cart item #%d was not found.', $itemId));
    }
}
