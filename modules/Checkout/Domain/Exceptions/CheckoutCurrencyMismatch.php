<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Exceptions;

use RuntimeException;

/**
 * A live-revalidated line's currency no longer matches the session's
 * resolved currency — the single-currency checkout invariant (PRD §6.5;
 * ADR-0010) is broken by a catalog-side currency change between
 * initiation and confirm. The session must be abandoned and restarted;
 * the buyer is never silently charged a mixed-currency order.
 *
 * @covers CHK-001 CHK-002
 */
final class CheckoutCurrencyMismatch extends RuntimeException
{
    public static function between(string $sessionCurrency, string $lineCurrency): self
    {
        return new self(sprintf(
            'The item currency "%s" no longer matches the checkout currency "%s"; please restart checkout.',
            $lineCurrency,
            $sessionCurrency,
        ));
    }
}
