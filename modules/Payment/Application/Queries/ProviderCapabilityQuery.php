<?php

declare(strict_types=1);

namespace Modules\Payment\Application\Queries;

use Common\Money\SupportedCurrencies;
use Modules\Payment\Application\Contracts\ProviderCapabilityQueryInterface;
use Modules\Payment\Config\PaymentRules;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\UnsupportedCurrency;

/**
 * Payment-route capability read (PAY-002 preflight; session-17 P0):
 * maps the CONFIGURED provider id to its declared capability currency
 * set and asserts the incoming currency against it — the pre-order
 * twin of the provider-side check inside the adapters' createPayment.
 *
 * The capability MAP is injected by the Infrastructure registrar
 * (DatabaseProvider::providerCapabilityQuery()), which mirrors the
 * adapter registry keys — 'fake' (default dev/test adapter) accepts the
 * MARKETPLACE set (IDR/USD; capability row value NULL), 'paypal'
 * carries the PayPal adapter's own PUBLIC capability list (PayPal's
 * official REST-API currency list, checked 2026-12-22; IDR is NOT on
 * it). The Application layer stays free of adapter imports; the map is
 * the single declaration point — a new adapter registration means a
 * capability row in the SAME change (a silent default-open route is
 * never allowed).
 *
 * Fail-closed invariants:
 *   - provider id with no registered adapter capability -> GatewayUnavailable
 *     (mirrors DatabaseProvider::paymentGateway()'s unknown-provider
 *     refusal — the route is refused BEFORE any order exists);
 *   - currency outside the marketplace set -> UnsupportedCurrency
 *     (forMarketplace) — the same floor InitiatePayment re-asserts at
 *     step 2b; both halves fail closed, neither bypasses the other;
 *   - the verdict is a PURE lookup — no adapter instantiation, no
 *     credentials, no transport, no state; deterministic under replay.
 *
 * @covers PAY-002
 */
final class ProviderCapabilityQuery implements ProviderCapabilityQueryInterface
{
    /**
     * @param array<string, list<string>|null> $providerCapability provider id -> declared
     *        capability currency list (NULL = accepts the marketplace set)
     * @param string|null $providerId explicit provider id (tests); null resolves the
     *        configured provider through PaymentRules
     */
    public function __construct(
        private readonly array $providerCapability,
        private readonly ?string $providerId = null,
    ) {
    }

    public function assertRouteSupported(string $currency): void
    {
        $provider = $this->providerId ?? PaymentRules::provider();
        $provider = strtolower(trim($provider));

        // (1) Provider must be a REGISTERED adapter capability — an
        // unregistered/typo'd provider id fails loud before any order
        // exists (fail-closed, mirroring the adapter registry).
        if ($provider === '' || ! array_key_exists($provider, $this->providerCapability)) {
            throw GatewayUnavailable::forProvider($provider);
        }

        $normalized = strtoupper(trim($currency));

        // (2) Marketplace allowlist floor (owner decision 2026-12-22:
        // IDR/USD) — the identical gate InitiatePayment re-asserts
        // against the persisted order; the preflight refuses the same
        // currencies, never a wider set.
        if (! SupportedCurrencies::isSupported($normalized)) {
            throw UnsupportedCurrency::forMarketplace($currency);
        }

        // (3) Provider capability set: null = the marketplace set
        // (fake dev/test adapter); otherwise the adapter's declared list
        // (e.g. PayPal's REST list — IDR is not on it).
        $providerCurrencies = $this->providerCapability[$provider] ?? null;
        $providerCurrencies ??= SupportedCurrencies::caseValues();

        if (! in_array($normalized, $providerCurrencies, true)) {
            throw UnsupportedCurrency::forProvider($provider, $currency, $providerCurrencies);
        }
    }
}
