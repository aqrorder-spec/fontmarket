<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Exceptions;

use RuntimeException;

/**
 * The cart cannot start (or finish) a checkout: empty, wholly inactive at
 * initiation, or with no purchasable line left after confirm-time live
 * revalidation (CHK-001: the cart must validate product/license activity
 * server-side before money moves; never a partial or stale-priced order).
 *
 * @covers CHK-001
 */
final class CartNotCheckable extends RuntimeException
{
    public static function emptyCart(): self
    {
        return new self('Your cart is empty; add at least one available item to check out.');
    }

    public static function allInactive(): self
    {
        return new self('Every item in your cart is no longer available; refresh your cart before checking out.');
    }

    public static function noPurchasableLines(): self
    {
        return new self('None of the items in this checkout are still available for purchase.');
    }
}
