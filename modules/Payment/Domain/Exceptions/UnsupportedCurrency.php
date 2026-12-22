<?php

declare(strict_types=1);

namespace Modules\Payment\Domain\Exceptions;

use RuntimeException;

/**
 * The request/persisted order currency is outside the marketplace
 * supported set (Common\Money\SupportedCurrencies — owner decision
 * 2026-12-22: IDR/USD), or outside a payment provider's own capability
 * set (e.g. PayPal's official REST-API currency list). Fail-closed: no
 * payment session is opened for a currency that cannot be processed.
 *
 * @covers PAY-001 PAY-002
 */
final class UnsupportedCurrency extends RuntimeException
{
    /** Marketplace set (owner decision 2026-12-22: IDR/USD). */
    public static function forMarketplace(string $currency): self
    {
        return new self(sprintf(
            'Currency "%s" is not supported by the marketplace (supported: %s).',
            $currency,
            implode(', ', \Common\Money\SupportedCurrencies::caseValues()),
        ));
    }

    /** Provider capability set (adapter-provided, e.g. PayPal REST list). */
    public static function forProvider(string $provider, string $currency, array $providerCurrencies): self
    {
        return new self(sprintf(
            'Currency "%s" is not supported by payment provider "%s" (provider supports: %s);'
            . ' the order stays unpaid — the owner must choose a payment route for this currency.',
            $currency,
            $provider,
            implode(', ', $providerCurrencies),
        ));
    }
}
