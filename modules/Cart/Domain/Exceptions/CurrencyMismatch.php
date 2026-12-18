<?php

declare(strict_types=1);

namespace Modules\Cart\Domain\Exceptions;

use RuntimeException;

/**
 * Single-currency cart guard tripped (carts.currency is resolved from the
 * first item; mixed-currency policy itself is TBD — DEC-008).
 *
 * @covers CHK-001
 */
final class CurrencyMismatch extends RuntimeException
{
    public static function between(string $cartCurrency, string $itemCurrency): self
    {
        return new self(sprintf(
            'Cart currency is %s; item currency %s cannot be mixed into a single-currency cart.',
            $cartCurrency,
            $itemCurrency,
        ));
    }
}
