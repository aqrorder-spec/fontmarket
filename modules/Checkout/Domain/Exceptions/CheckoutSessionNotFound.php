<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Exceptions;

use RuntimeException;

/**
 * Checkout session not found — or not owned by the requesting buyer.
 *
 * The two cases are deliberately indistinguishable to the caller (IDOR
 * discipline: a foreign session ref must render exactly like an unknown
 * one, never a data leak); the presentation layer maps this to 404.
 *
 * @covers CHK-001 CHK-004
 */
final class CheckoutSessionNotFound extends RuntimeException
{
    public static function forRef(string $sessionRef): self
    {
        return new self(sprintf('Checkout session "%s" was not found.', $sessionRef));
    }
}
