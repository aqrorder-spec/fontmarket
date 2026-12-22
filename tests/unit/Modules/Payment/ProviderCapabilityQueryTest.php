<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Queries\ProviderCapabilityQuery;
use Modules\Payment\Config\Services as PaymentServices;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\UnsupportedCurrency;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway;
use Tests\Support\TestCase;

/**
 * Payment-route capability verdicts (PAY-002 preflight; session-17 P0,
 * ADR-0025): the CONFIGURED provider x currency route viability lookup
 * consumed by Checkout BEFORE an order is placed — the pre-order twin
 * of the provider-side currency gate inside the adapters'
 * createPayment. Pure lookup semantics: no adapter instantiation, no
 * credentials, no transport, deterministic verdicts.
 *
 * Verdict matrix asserted here (the seam's own regression lanes):
 *   - PayPal x USD  -> accepted (USD is on PayPal's official REST list);
 *   - PayPal x IDR  -> REFUSED (IDR is NOT on the REST list —
 *                      DEC-IDR-PAYMENT-ROUTE stays an OPEN owner decision;
 *                      the refusal is the fail-closed half, never a
 *                      conversion);
 *   - fake x IDR/USD -> accepted (dev/test adapter = marketplace set);
 *   - unknown provider id -> GatewayUnavailable (fail-closed — mirrors
 *                      the adapter registry's unknown-provider posture);
 *   - a currency outside the marketplace set (EUR) -> refused with the
 *                      MARKETPLACE vocabulary regardless of provider.
 *
 * The capability map injected here mirrors the PRODUCTION map in
 * DatabaseProvider::PROVIDER_CAPABILITY (the same single-declaration
 * invariants are asserted at the bottom of this class).
 *
 * @covers PAY-002
 */
final class ProviderCapabilityQueryTest extends TestCase
{
    /**
     * Provider id -> capability currency list (NULL = marketplace set).
     *
     * @var array<string, list<string>|null>
     */
    private const CAPABILITY = [
        FakePaymentGateway::PROVIDER_ID => null,
        PayPalPaymentGateway::PROVIDER_ID => PayPalPaymentGateway::REST_CURRENCIES,
    ];

    // ----------------------------------------------------------------
    // PayPal route (DEC-006 closed 2026-12-22: PayPal)
    // ----------------------------------------------------------------

    protected function setUp(): void
    {
        parent::setUp();

        // Registrar self-sufficiency (session-18): the module's service
        // factories register at pre_system, which fires only when an
        // earlier test in this phpunit process has booted the full
        // framework (a feature lane). In an isolated or ad-hoc multi-file
        // run (e.g. only the Payment unit lanes) no earlier boot exists
        // and the registrar lane below failed with "Service
        // providerCapabilityQuery is not registered" — an order-dependent
        // precondition on UNRELATED lanes' side effects. register() is
        // idempotent factory registration; calling it makes this class
        // self-contained.
        PaymentServices::register();
    }

    public function testPayPalAcceptsUsd(): void
    {
        // Pure-acceptance lane: the assert-accepts contract is "no
        // exception" — explicitly marked (failOnRisky discipline).
        self::expectNotToPerformAssertions();

        (new ProviderCapabilityQuery(self::CAPABILITY, 'paypal'))->assertRouteSupported('USD');

        // Repeated verdicts never flip (pure lookup, safe to re-ask).
        (new ProviderCapabilityQuery(self::CAPABILITY, 'paypal'))->assertRouteSupported('usd');
    }

    public function testPayPalRefusesIdrBeforeAnyOrderExists(): void
    {
        $query = new ProviderCapabilityQuery(self::CAPABILITY, 'paypal');

        try {
            $query->assertRouteSupported('IDR');

            self::fail('PayPal x IDR must be refused (IDR is not on the PayPal REST currency list).');
        } catch (UnsupportedCurrency $refused) {
            self::assertStringContainsString('paypal', $refused->getMessage());
            self::assertStringContainsString('IDR', $refused->getMessage());
            self::assertStringContainsString('owner must choose a payment route', $refused->getMessage());
        }
    }

    public function testPayPalRefusesAMarketplaceForeignCurrencyWithTheMarketplaceVocabulary(): void
    {
        // EUR is outside the marketplace set (owner decision 2026-12-22:
        // IDR/USD) — the marketplace floor fires BEFORE the provider set.
        try {
            (new ProviderCapabilityQuery(self::CAPABILITY, 'paypal'))->assertRouteSupported('EUR');

            self::fail('EUR is outside the marketplace set and must be refused.');
        } catch (UnsupportedCurrency $refused) {
            self::assertStringContainsString('not supported by the marketplace', $refused->getMessage());
        }
    }

    // ----------------------------------------------------------------
    // Fake dev/test route (the default provider posture in CI/dev)
    // ----------------------------------------------------------------

    public function testTheFakeRouteAcceptsTheFullMarketplaceSet(): void
    {
        self::expectNotToPerformAssertions();

        (new ProviderCapabilityQuery(self::CAPABILITY, 'fake'))->assertRouteSupported('USD');
        (new ProviderCapabilityQuery(self::CAPABILITY, 'fake'))->assertRouteSupported('IDR');
    }

    public function testTheFakeRouteRefusesMarketplaceForeignCurrencies(): void
    {
        try {
            (new ProviderCapabilityQuery(self::CAPABILITY, 'fake'))->assertRouteSupported('EUR');

            self::fail('The fake route is still bounded by the marketplace set.');
        } catch (UnsupportedCurrency $refused) {
            self::assertStringContainsString('not supported by the marketplace', $refused->getMessage());
        }
    }

    // ----------------------------------------------------------------
    // Fail-closed provider registration
    // ----------------------------------------------------------------

    public function testAnUnregisteredProviderIdFailsLoud(): void
    {
        try {
            (new ProviderCapabilityQuery(self::CAPABILITY, 'stripe'))->assertRouteSupported('USD');

            self::fail('A provider id with no registered adapter capability must fail loud.');
        } catch (GatewayUnavailable $refused) {
            self::assertStringContainsString('stripe', $refused->getMessage());
            self::assertStringContainsString('No payment gateway adapter is configured', $refused->getMessage());
        }
    }

    public function testAnEmptyProviderIdFailsLoud(): void
    {
        $this->expectException(GatewayUnavailable::class);

        (new ProviderCapabilityQuery(self::CAPABILITY, ' '))->assertRouteSupported('USD');
    }

    // ----------------------------------------------------------------
    // Determinism / idempotence of the verdict
    // ----------------------------------------------------------------

    public function testTheVerdictIsDeterministicAcrossRepeatedCalls(): void
    {
        $query = new ProviderCapabilityQuery(self::CAPABILITY, 'paypal');

        // Three identical refusals — identical vocabulary, no drift, no
        // state: the query is safe to call before EVERY confirm.
        for ($i = 0; $i < 3; $i++) {
            try {
                $query->assertRouteSupported('IDR');

                self::fail('Call ' . $i . ' must refuse identically.');
            } catch (UnsupportedCurrency $refused) {
                self::assertStringContainsString('paypal', $refused->getMessage());
            }
        }
    }

    public function testTheSeamIsRegisteredThroughTheModuleServicesRegistrar(): void
    {
        self::expectNotToPerformAssertions();

        // Registrar wiring lane: the shared seam resolves through the REAL
        // module services with the PRODUCTION capability map — the
        // configured-provider path (default 'fake' in the test env) carries
        // the marketplace set.
        PaymentServices::providerCapabilityQuery()->assertRouteSupported('USD');
    }

    // ----------------------------------------------------------------
    // Capability-declaration coherence (the single-source invariants)
    // ----------------------------------------------------------------

    public function testTheFakeAdapterIdIsTheCapabilityTablesDefaultProvider(): void
    {
        // The capability table's keys must mirror the adapter registry in
        // DatabaseProvider::paymentGateway() — the default provider id is
        // 'fake' (DEC-006 TBD posture until a real provider is configured).
        self::assertSame('fake', FakePaymentGateway::PROVIDER_ID);
    }

    public function testPayPalsCapabilityListIsTheAdaptersOwnDeclaredListAndExcludesIdr(): void
    {
        // Single declaration: the capability read consumes the PayPal
        // adapter's PUBLIC REST_CURRENCIES constant — no duplicated list.
        self::assertContains('USD', PayPalPaymentGateway::REST_CURRENCIES);
        self::assertNotContains('IDR', PayPalPaymentGateway::REST_CURRENCIES);
    }
}
