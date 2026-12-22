<?php

declare(strict_types=1);

namespace Modules\Checkout\Domain\Exceptions;

use Common\Money\SupportedCurrencies;
use RuntimeException;

/**
 * The resolved cart currency is outside the marketplace supported set
 * (Common\Money\SupportedCurrencies — owner decision 2026-12-22: IDR/USD).
 *
 * Unreachable through the write path (pricing/catalog enforcement); this
 * gate exists so a legacy/drifted cart row can never open a checkout
 * session (and from there an order) in an unsupported currency — the
 * fail-closed server-side enforcement point of the currency allowlist
 * (PRD §6.5/§6.9; owner decision "Supported currencies: IDR, USD").
 *
 * @covers CHK-001 CHK-002
 */
final class UnsupportedCheckoutCurrency extends RuntimeException
{
    public static function forCurrency(string $currency): self
    {
        return new self(sprintf(
            'Currency "%s" is not supported by the marketplace (supported: %s).',
            $currency,
            implode(', ', SupportedCurrencies::caseValues()),
        ));
    }
}
