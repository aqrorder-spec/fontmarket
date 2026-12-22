<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Payment\Application\Contracts\ProviderCapabilityQueryInterface;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\UnsupportedCurrency;

/**
 * Test double for the Payment module's route-capability seam consumed by
 * Checkout (ProviderCapabilityQueryInterface — session-17 P0, ADR-0025):
 * mirrors the REAL ProviderCapabilityQuery semantics so the confirm
 * use-case lanes can script the provider x currency verdict:
 *   - a currency OUTSIDE the marketplace set (IDR/USD) is refused with
 *     UnsupportedCurrency::forMarketplace (the floor the real query
 *     re-asserts first);
 *   - a currency outside the scripted PROVIDER capability list is
 *     refused with UnsupportedCurrency::forProvider (e.g. a
 *     PayPal-shaped list without IDR — the PayPal x IDR pre-order
 *     refusal lane);
 *   - provider 'unavailable' mode refuses with GatewayUnavailable (the
 *     no-registered-adapter posture);
 *   - null capability list = accepts the full marketplace set (the fake
 *     dev/test adapter posture — the default, keeping the legacy
 *     checkout lanes green in both IDR and USD).
 */
final class StubProviderCapabilityQuery implements ProviderCapabilityQueryInterface
{
    public function __construct(
        private readonly ?array $providerCurrencies = null,
        private readonly bool $providerUnavailable = false,
    ) {
    }

    public function assertRouteSupported(string $currency): void
    {
        if ($this->providerUnavailable) {
            throw GatewayUnavailable::forProvider('stub-unconfigured');
        }

        $normalized = strtoupper(trim($currency));

        if (! \Common\Money\SupportedCurrencies::isSupported($normalized)) {
            throw UnsupportedCurrency::forMarketplace($currency);
        }

        $providerCurrencies = $this->providerCurrencies
            ?? \Common\Money\SupportedCurrencies::caseValues();

        if (! in_array($normalized, $providerCurrencies, true)) {
            throw UnsupportedCurrency::forProvider('stub', $currency, $providerCurrencies);
        }
    }
}
