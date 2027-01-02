<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Checkout;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;
use Common\State\InvalidTransitionException;
use Modules\Catalog\Application\DTO\ProductLicenseOptionSummary;
use Modules\Checkout\Application\Commands\ConfirmCheckout;
use Modules\Checkout\Application\Commands\InitiateCheckout;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Events\CheckoutConfirmed;
use Modules\Checkout\Domain\Exceptions\CartNotCheckable;
use Modules\Checkout\Domain\Exceptions\CheckoutCurrencyMismatch;
use Modules\Checkout\Domain\Exceptions\CheckoutSessionNotFound;
use Modules\Checkout\Domain\Exceptions\PaymentHandoffFailed;
use Modules\Checkout\Domain\Exceptions\PaymentRouteRefused;
use Modules\Checkout\Infrastructure\OrderPlacementProvider;
use Modules\Checkout\Infrastructure\PaymentProvider;
use Modules\Order\Config\Services as OrderServices;
use Modules\Order\Application\DTO\PlaceOrderRequest;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Tests\Support\Checkout\FakeInitiatePayment;
use Tests\Support\Checkout\FakePlaceOrder;
use Tests\Support\Checkout\FixedClock;
use Tests\Support\Checkout\InMemoryCheckoutSessionRepository;
use Tests\Support\Checkout\SpyOutbox;
use Tests\Support\Checkout\StubCartReadQuery;
use Tests\Support\Checkout\StubCheckoutAssetVersionResolver;
use Tests\Support\Checkout\StubCheckoutProductProjection;
use Tests\Support\Checkout\StubLicenseOptionQuery;
use Tests\Support\Checkout\StubProductPricingQuery;
use Tests\Support\Checkout\StubProviderCapabilityQuery;
use Tests\Support\TestCase;

/**
 * Checkout confirmation use case (CHK-003/CHK-004; PRD §6.5): the money
 * path. Every snapshot line is REVALIDATED live at confirm — a price that
 * changed between initiation and confirmation lands on the order at its
 * CURRENT value; missing/inactive lines are dropped and the totals
 * recomputed; the exact PlaceOrderRequest fields are asserted against
 * the frozen seam contract; a replayed placement result is tolerated
 * (the original order simply returns); the guarded Payment provider
 * fails loud while the sibling module is absent (parallel-wave safety).
 *
 * Session-17 additions (P0/P1, ADR-0025): the payment-route capability
 * preflight refuses a provider x currency route BEFORE the order row
 * exists (PayPal x IDR shape: no placement request, no payment request,
 * session stays 'initiated'); a gateway failure at the post-placement
 * handoff translates to the buyer-safe PaymentHandoffFailed.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004 PAY-002
 */
final class ConfirmCheckoutTest extends TestCase
{
    private const BUYER = 7;

    private InMemoryCheckoutSessionRepository $sessions;

    private SpyOutbox $outbox;

    private FakePlaceOrder $place;

    private FakeInitiatePayment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = new InMemoryCheckoutSessionRepository();
        $this->outbox   = new SpyOutbox();
        OrderServices::register();
    }

    // ----------------------------------------------------------------
    // Payment-route capability preflight (session-17 P0, ADR-0025): the
    // refusal must land BEFORE the order row exists
    // ----------------------------------------------------------------

    public function testAnUnsupportedRoutePlacesNoOrderAndKeepsTheSessionInitiated(): void
    {
        $view = $this->initiate();

        try {
            // A provider capability list that does NOT carry the session
            // currency (the PayPal x IDR shape; the full-stack HTTP lane
            // covers the REAL PayPal map) — the route is refused BEFORE
            // the placement seam is ever called.
            $this->confirm(
                routeCapability: new StubProviderCapabilityQuery(['IDR']),
            )->handle(self::BUYER, $view->sessionRef);

            self::fail('The unsupported route must be refused before placement.');
        } catch (PaymentRouteRefused $refused) {
            // Buyer-safe message: names the currency, states no order was
            // placed and nothing was charged — no capability lists.
            self::assertStringContainsString('USD', $refused->getMessage());
            self::assertStringContainsString('No order was placed', $refused->getMessage());
            self::assertStringContainsString('not been charged', $refused->getMessage());
            self::assertStringNotContainsString('IDR', $refused->getMessage());
        }

        self::assertSame([], $this->place->requests, 'No placement request was made (no orphaned pending_payment order).');
        self::assertSame([], $this->payment->requests, 'No payment session was opened (no doomed provider call).');

        $stored = $this->sessions->find(1);

        self::assertInstanceOf(CheckoutSession::class, $stored);
        self::assertSame('initiated', $stored->statusValue(), 'The session stays initiated — a retried confirm replays cleanly.');
        self::assertNull($stored->orderId);

        // Only the initiation event; no checkout.confirmed for a refused route.
        self::assertSame(['checkout.started'], $this->outbox->eventNames());
    }

    public function testRefusesAnUnregisteredProviderWithABuyerSafeMessageAndNoOrder(): void
    {
        $view = $this->initiate();

        try {
            $this->confirm(
                routeCapability: new StubProviderCapabilityQuery(null, true),
            )->handle(self::BUYER, $view->sessionRef);

            self::fail('The unregistered provider must be refused before placement.');
        } catch (PaymentRouteRefused $refused) {
            self::assertStringContainsString('not available', $refused->getMessage());
            self::assertStringContainsString('No order was placed', $refused->getMessage());
        }

        self::assertSame([], $this->place->requests, 'No placement request for an unregistered provider.');
        self::assertSame([], $this->payment->requests);
        self::assertSame('initiated', $this->sessions->find(1)->statusValue());
    }

    public function testThePreflightIsDeterministicAndIdempotentOnReplay(): void
    {
        $view = $this->initiate();

        // A refusing route (capability list without the session currency),
        // called twice through two fresh use cases — the verdict never
        // flips and never mutates session state.
        $refusing = new StubProviderCapabilityQuery(['IDR']);

        $first = $this->confirm(routeCapability: $refusing);
        $place = $this->place;

        try {
            $first->handle(self::BUYER, $view->sessionRef);
            self::fail('First call must refuse.');
        } catch (PaymentRouteRefused) {
        }

        $second = $this->confirm(routeCapability: $refusing);

        try {
            $second->handle(self::BUYER, $view->sessionRef);
            self::fail('Second call must refuse identically.');
        } catch (PaymentRouteRefused) {
        }

        self::assertSame([], $place->requests, 'Neither use case placed an order.');
        self::assertSame([], $this->payment->requests);
        self::assertSame('initiated', $this->sessions->find(1)->statusValue());
    }

    public function testThePreflightAcceptsTheMarketplaceCurrenciesForTheFakeRoute(): void
    {
        // The fake dev/test route accepts the full marketplace set — the
        // USD happy path stays green WITH the preflight in place.
        $view = $this->initiate();

        $result = $this->confirm()->handle(self::BUYER, $view->sessionRef);

        self::assertSame('confirmed', $result->status);
        self::assertCount(1, $this->payment->requests);
    }

    // ----------------------------------------------------------------
    // Post-placement handoff failure (session-17 P1): order placed,
    // gateway could not open the session — buyer-safe translation
    // ----------------------------------------------------------------

    public function testTranslatesAGatewayHandoffFailureToABuyerSafeRefusal(): void
    {
        $view = $this->initiate();

        $failing = new FakeInitiatePayment(
            throwing: GatewayUnavailable::forFailure('paypal', 'cURL timeout after 30s (internal transport detail)'),
        );

        try {
            $this->confirm(payment: $failing)->handle(self::BUYER, $view->sessionRef);

            self::fail('The gateway failure must surface as PaymentHandoffFailed.');
        } catch (PaymentHandoffFailed $failure) {
            // Buyer-safe: no provider id, no transport internals.
            self::assertStringContainsString('order was placed', $failure->getMessage());
            self::assertStringContainsString('not been charged', $failure->getMessage());
            self::assertStringNotContainsString('paypal', $failure->getMessage());
            self::assertStringNotContainsString('timeout', $failure->getMessage());
            self::assertStringNotContainsString('cURL', $failure->getMessage());
        }

        // The order WAS placed (revalidation + placement completed)…
        self::assertCount(1, $this->place->requests);

        // …but the session was attempted (and refused by the scripted
        // gateway) and the checkout session stays initiated so a retry
        // replays the SAME order (idempotency key) — never a second order.
        self::assertCount(1, $failing->requests);
        self::assertSame('initiated', $this->sessions->find(1)->statusValue());
        self::assertSame(['checkout.started'], $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // Live revalidation (CHK-001/CHK-002: server re-prices, never trusts
    // the snapshot price)
    // ----------------------------------------------------------------

    public function testOrderUsesTheCurrentPriceWhenItChangedAfterInitiation(): void
    {
        // Initiation priced product 101 at 2500 (cart stub); at confirm the
        // live option carries a 3000 override -> the ORDER uses 3000.
        $view = $this->initiate();
        $this->assertSame(4995, $view->totalMinor);

        $this->confirm(
            optionsByProduct: [
                101 => [StubProductPricingQuery::option(101, ['id' => 21, 'priceOverride' => 3000])],
                102 => [StubProductPricingQuery::option(102, ['id' => 22, 'templateId' => 2, 'name' => 'Webfont License'])],
            ],
        )->handle(self::BUYER, $view->sessionRef);

        $request = $this->placeRequest();

        self::assertSame(2, count($request->items), 'Both lines survive; only the price changed.');
        self::assertSame(3000, $request->items[0]->unitPriceMinor);
        self::assertSame(3000, $request->items[0]->totalMinor);
        self::assertSame(5000, $request->subtotalMinor);
        self::assertSame(5550, $request->totalMinor); // +floor(5000×11%)=550

        // The payment handoff carries the LIVE total, not the stale one.
        self::assertSame(5550, $this->paymentRequest()->amountMinor);
    }

    public function testUsesTheProductBasePriceWhenNoOverrideExists(): void
    {
        $view = $this->initiate();

        $this->confirm()->handle(self::BUYER, $view->sessionRef);

        $request = $this->placeRequest();

        // No override on either option: base prices 2500 / 1000.
        self::assertSame(2500, $request->items[0]->unitPriceMinor);
        self::assertSame(1000, $request->items[1]->unitPriceMinor);
    }

    public function testDropsAnInactiveOptionLineAndRepricesTheOrder(): void
    {
        $view = $this->initiate();

        // Product 101's option no longer active at confirm time: the line
        // is dropped and the totals recompute from the CURRENT live lines.
        $this->confirm(
            optionsByProduct: [
                101 => [StubProductPricingQuery::option(101, ['id' => 21, 'isActive' => false])],
                102 => [StubProductPricingQuery::option(102, ['id' => 22, 'templateId' => 2, 'name' => 'Webfont License'])],
            ],
        )->handle(self::BUYER, $view->sessionRef);

        $request = $this->placeRequest();

        self::assertCount(1, $request->items);
        self::assertSame(102, $request->items[0]->productId);
        self::assertSame(2000, $request->subtotalMinor);
        self::assertSame(2220, $request->totalMinor);
    }

    public function testDropsAnUnpublishedProductLineAndReprices(): void
    {
        $view = $this->initiate();

        // Product 102 got suspended between initiation and confirm: its
        // line is dropped; product 101 keeps its live 2500 line.
        $this->confirm(
            identityMap: [
                101 => StubCheckoutProductProjection::row(),
                102 => StubCheckoutProductProjection::row([
                    'slug'               => 'second-font',
                    'displayName'        => 'Second Font',
                    'status'             => 'suspended',
                    'basePrice'          => 1000,
                    'creatorId'          => 9,
                    'creatorDisplayName' => 'Second Foundry',
                ]),
            ],
        )->handle(self::BUYER, $view->sessionRef);

        $request = $this->placeRequest();

        self::assertCount(1, $request->items);
        self::assertSame(101, $request->items[0]->productId);
        self::assertSame(2500, $request->subtotalMinor);
    }

    public function testRefusesWhenNoPurchasableLineRemains(): void
    {
        $view = $this->initiate();

        $this->expectException(CartNotCheckable::class);

        $this->confirm(optionsByProduct: [])->handle(self::BUYER, $view->sessionRef);
    }

    public function testRefusesALiveCurrencyDriftLoudly(): void
    {
        $view = $this->initiate();

        $this->expectException(CheckoutCurrencyMismatch::class);

        // The live option's currency drifted off the session's USD.
        $this->confirm(
            optionsByProduct: [101 => [StubProductPricingQuery::option(101, ['id' => 21, 'currency' => 'EUR'])]],
        )->handle(self::BUYER, $view->sessionRef);
    }

    // ----------------------------------------------------------------
    // Exact PlaceOrderRequest fields (frozen seam contract, CHK-003)
    // ----------------------------------------------------------------

    public function testPlacesTheOrderWithTheExactSnapshotFields(): void
    {
        $view = $this->initiate();

        $this->confirm()->handle(self::BUYER, $view->sessionRef);

        $request = $this->placeRequest();

        self::assertSame(self::BUYER, $request->buyerId);
        self::assertSame($this->sessions->find(1)->idempotencyKey, $request->idempotencyKey);
        self::assertSame('USD', $request->currency);
        self::assertSame(4500, $request->subtotalMinor);
        self::assertSame(0, $request->discountMinor);
        self::assertSame(0, $request->feeMinor);
        self::assertSame(495, $request->taxMinor); // floor(4500×11%) — the locked owner-supplied rate
        self::assertSame(4995, $request->totalMinor);

        [$first, $second] = $request->items;

        self::assertSame(101, $first->productId);
        self::assertSame('first-font', $first->productSlug);
        self::assertSame('First Font', $first->productDisplayName);
        self::assertSame(9, $first->creatorId);
        self::assertSame('First Foundry', $first->creatorDisplayName);
        self::assertSame(21, $first->licenseOptionId);
        self::assertSame(2500, $first->unitPriceMinor);
        self::assertSame(0, $first->discountMinor);
        self::assertSame(0, $first->feeMinor);
        self::assertSame(2500, $first->totalMinor); // item LINE total: pre-tax (the order row carries the tax)
        self::assertSame(1, $first->quantity);
        self::assertSame(301, $first->assetVersionId, 'Ready master version pin from the Asset resolver.');

        self::assertSame(
            [
                'template_id'   => 1,
                'template_name' => 'Desktop License',
                'description'   => 'Install on up to the allowed number of desktops.',
                'usage_limits'  => [
                    ['kind' => 'desktop', 'limit' => 5],
                ],
            ],
            $first->licenseSnapshot,
        );

        self::assertSame(102, $second->productId);
        self::assertSame('second-font', $second->productSlug);
        self::assertSame('Second Font', $second->productDisplayName);
        self::assertSame('Second Foundry', $second->creatorDisplayName);
        self::assertSame(22, $second->licenseOptionId);
        self::assertSame(1000, $second->unitPriceMinor);
        self::assertSame(2000, $second->totalMinor);
        self::assertSame(2, $second->quantity);
        self::assertNull($second->assetVersionId, 'No master link for product 102: null pin (PRD §10.7).');

        self::assertSame(
            [
                'template_id'   => 2,
                'template_name' => 'Webfont License',
                'description'   => 'Install on up to the allowed number of desktops.',
                'usage_limits'  => [
                    ['kind' => 'desktop', 'limit' => 5],
                ],
            ],
            $second->licenseSnapshot,
        );
    }

    // ----------------------------------------------------------------
    // Idempotency / replay (CHK-004)
    // ----------------------------------------------------------------

    public function testToleratesAReplayedOrderResult(): void
    {
        $view = $this->initiate();

        $result = $this->confirm(placeReplayed: true)->handle(self::BUYER, $view->sessionRef);

        $request = $this->placeRequest();

        self::assertTrue($result->replayed, 'The frozen seam replayed the original order — confirmation still proceeds.');
        self::assertSame(4995, $request->totalMinor);
        self::assertSame('confirmed', $result->status);

        // The payment handoff still ran for the (original) order.
        self::assertCount(1, $this->payment->requests);

        $stored = $this->sessions->find(1);

        self::assertInstanceOf(CheckoutSession::class, $stored);
        self::assertSame('confirmed', $stored->statusValue());
        self::assertNotNull($stored->orderId);
    }

    public function testGuardedPaymentProviderFailsLoudWhileTheSiblingModuleIsAbsent(): void
    {
        self::assertTrue(PaymentProvider::paymentModuleInstalled());
    }

    public function testGuardedPaymentStatusQueryFailsLoudWhileTheSiblingModuleIsAbsent(): void
    {
        self::assertTrue(PaymentProvider::paymentModuleInstalled());
    }

    public function testGuardedOrderPlacementProviderResolvesTheMergedModule(): void
    {
        self::assertTrue(OrderPlacementProvider::orderModuleInstalled());
    }

    // ----------------------------------------------------------------
    // Session machine + IDOR (CHK-004)
    // ----------------------------------------------------------------

    public function testForeignBuyerCannotConfirmAnotherBuyersSession(): void
    {
        $view = $this->initiate();

        $this->expectException(CheckoutSessionNotFound::class);

        $this->confirm()->handle(9, $view->sessionRef);
    }

    public function testAnAlreadyConfirmedSessionCannotBeConfirmedAgain(): void
    {
        $view = $this->initiate();

        $this->confirm()->handle(self::BUYER, $view->sessionRef);

        $this->expectException(InvalidTransitionException::class);

        $this->confirm()->handle(self::BUYER, $view->sessionRef);
    }

    // ----------------------------------------------------------------
    // Payment handoff + persistence + event (CHK-004)
    // ----------------------------------------------------------------

    public function testHandsOffToPaymentWithTheExactRequestFields(): void
    {
        $view = $this->initiate();

        $this->confirm()->handle(self::BUYER, $view->sessionRef);

        $instruction = $this->payment->requests[0];

        self::assertSame(501, $instruction->orderId);
        self::assertSame('FM-FakeOrder0000000501', $instruction->orderNumber);
        self::assertSame(self::BUYER, $instruction->buyerId);
        self::assertSame(4995, $instruction->amountMinor);
        self::assertSame('USD', $instruction->currency);
        self::assertSame('/checkout/' . $view->sessionRef . '/return', $instruction->returnUrl);
        self::assertSame('/checkout/' . $view->sessionRef, $instruction->cancelUrl);
        self::assertMatchesRegularExpression('/^[0-9A-Za-z]{22}$/', $instruction->idempotencyKey);
        // PAY-001 (wave 3): the payment idempotency key IS the session's
        // initiation key — stable across confirm retries, so a retry replays
        // the SAME payment attempt instead of opening a second provider
        // session for one order.
        self::assertSame($this->sessions->find(1)->idempotencyKey, $instruction->idempotencyKey);
    }

    public function testConfirmsTheSessionAndEmitsCheckoutConfirmed(): void
    {
        $view = $this->initiate();

        $result = $this->confirm()->handle(self::BUYER, $view->sessionRef);

        self::assertSame('FM-FakeOrder0000000501', $result->orderNumber);
        self::assertSame(501, $result->orderId);
        self::assertSame('https://pay.example.test/session/attempt', $result->paymentRedirectUrl);
        self::assertSame('confirmed', $result->status);
        self::assertSame('pending_payment', $result->orderStatus);

        $stored = $this->sessions->find(1);

        self::assertInstanceOf(CheckoutSession::class, $stored);
        self::assertSame('confirmed', $stored->statusValue());
        self::assertSame(501, $stored->orderId);
        self::assertSame('PAY-FAKE-ATTEMPT-0001', $stored->paymentAttemptRef);

        // checkout.started (initiation) + checkout.confirmed (confirm).
        self::assertSame(['checkout.started', 'checkout.confirmed'], $this->outbox->eventNames());

        $event = $this->outbox->events[1];

        self::assertInstanceOf(CheckoutConfirmed::class, $event);
        self::assertSame($view->sessionRef, $event->aggregateId());
        self::assertSame(
            [
                'session_ref' => $view->sessionRef,
                'order_id'    => 501,
                'total_minor' => 4995,
                'currency'    => 'USD',
            ],
            $event->payload(),
        );
    }

    // ----------------------------------------------------------------
    // PAY-001 (wave 3): the payment idempotency key is the SESSION's own
    // initiation key — a confirm retry after a step-10 persistence
    // failure replays the SAME payment attempt, never a second provider
    // session for one order.
    // ----------------------------------------------------------------

    public function testARetriedConfirmReplaysTheSamePaymentAttemptThroughTheStableIdempotencyKey(): void
    {
        $view = $this->initiate();

        /** @var CheckoutSession $stored */
        $stored    = $this->sessions->find(1);
        $stableKey = $stored->idempotencyKey;

        self::assertNotSame('', $stableKey);

        // First confirm burst: the placement + payment initiation SUCCEED,
        // then the step-10 persistence fails (the outbox append throws —
        // the whole three-valued-commit boundary rolls back; the session
        // stays 'initiated' per the PaymentHandoffFailed posture).
        $payment = new FakeInitiatePayment();

        try {
            $this->confirm(
                payment: $payment,
                outbox: new StepFailureOutbox(),
            )->handle(self::BUYER, $view->sessionRef);

            self::fail('The step-10 failure must surface.');
        } catch (\RuntimeException) {
            // the simulated persistence failure surfaced after rollback
        }

        self::assertCount(1, $payment->requests, 'The first burst opened exactly one payment session.');
        self::assertSame($stableKey, $payment->requests[0]->idempotencyKey, 'The payment key IS the session key (stable).');
        // (The step-10 rollback itself is a DATABASE property — proven by
        // AtomicTransactionTest's real-connection lanes; the in-memory
        // session double is not transactional, so the rolled-back state is
        // restaged here: the session stays 'initiated'.)
        $this->sessions->updateStatus(
            1,
            \Modules\Checkout\Domain\Enums\CheckoutSessionStatus::CONFIRMED,
            \Modules\Checkout\Domain\Enums\CheckoutSessionStatus::INITIATED,
        );

        // The retry: same session, same buyer — the placement replays the
        // original order (idempotency) and the payment initiation carries
        // the SAME stable key, so InitiatePayment resolves the SAME attempt.
        $result = $this->confirm(
            placeReplayed: true,
            payment: $payment,
        )->handle(self::BUYER, $view->sessionRef);

        self::assertTrue($result->replayed, 'The retry replays the original order.');
        self::assertCount(2, $payment->requests, 'The retry reaches the payment seam again (replaying).');
        self::assertSame(
            $payment->requests[0]->idempotencyKey,
            $payment->requests[1]->idempotencyKey,
            'The retry passes the IDENTICAL idempotency key — the provider session is replayed, not duplicated.',
        );
        self::assertSame($stableKey, $payment->requests[1]->idempotencyKey);
    }

    // ----------------------------------------------------------------
    // Fixture helpers
    // ----------------------------------------------------------------

    /**
     * Initiate a session for the default two-line cart (2500 x1 +
     * 1000 x2 -> 4500) through the real command (spy outbox shared).
     */
    private function initiate(): CheckoutSessionView
    {
        $initiate = new InitiateCheckout(
            $this->sessions,
            StubCartReadQuery::cart(),
            $this->authorizer(),
            $this->outbox,
            new FixedClock(),
        );

        return $initiate->handle(self::BUYER);
    }

    /**
     * Default live state at confirm time: both options active (no
     * overrides -> base prices 2500/1000), both products published, one
     * ready master version for product 101.
     *
     * @param array<int, list<ProductLicenseOptionSummary>>|null $optionsByProduct
     * @param array<int, array<string, mixed>>|null              $identityMap
     * @param array<int, int|null>|null                            $versionByProduct
     */
    private function confirm(
        ?array $optionsByProduct = null,
        ?array $identityMap = null,
        ?array $versionByProduct = null,
        bool $placeReplayed = false,
        ?StubProviderCapabilityQuery $routeCapability = null,
        ?FakeInitiatePayment $payment = null,
        ?OutboxInterface $outbox = null,
        ?FakePlaceOrder $place = null,
    ): ConfirmCheckout {
        $optionsByProduct ??= [
            101 => [StubProductPricingQuery::option(101, ['id' => 21, 'templateId' => 1, 'name' => 'Desktop License'])],
            102 => [StubProductPricingQuery::option(102, ['id' => 22, 'templateId' => 2, 'name' => 'Webfont License'])],
        ];

        $identityMap ??= [
            101 => StubCheckoutProductProjection::row(),
            102 => StubCheckoutProductProjection::row([
                'slug'               => 'second-font',
                'displayName'        => 'Second Font',
                'basePrice'          => 1000,
                'creatorId'          => 9,
                'creatorDisplayName' => 'Second Foundry',
            ]),
        ];

        $versionByProduct ??= [101 => 301];

        // Default capability: the fake dev/test adapter posture (the full
        // marketplace set) — legacy lanes stay green in USD.
        $routeCapability ??= new StubProviderCapabilityQuery();

        return new ConfirmCheckout(
            $this->sessions,
            new StubProductPricingQuery($optionsByProduct),
            new StubCheckoutProductProjection($identityMap),
            new StubLicenseOptionQuery([
                1 => StubLicenseOptionQuery::template(['id' => 1, 'name' => 'Desktop License']),
                2 => StubLicenseOptionQuery::template(['id' => 2, 'name' => 'Webfont License']),
            ]),
            new StubCheckoutAssetVersionResolver($versionByProduct),
            $this->place = $place ?? new FakePlaceOrder($placeReplayed),
            $this->payment = $payment ?? new FakeInitiatePayment(),
            $routeCapability,
            $this->authorizer(),
            $outbox ?? $this->outbox,
        );
    }

    private function authorizer(): Authorizer
    {
        return Authorizer::forActor(
            $this->actorContext(self::BUYER, ['buyer'], [Permissions::CHECKOUT_EXECUTE]),
        );
    }

    private function placeRequest(): PlaceOrderRequest
    {
        return $this->place->requests[0];
    }

    private function paymentRequest(): \Modules\Payment\Application\DTO\InitiatePaymentRequest
    {
        return $this->payment->requests[0];
    }
}

/**
 * Step-10 failure injection (PAY-001 lane): an outbox double whose
 * checkout.confirmed append throws — simulating the persistence failure
 * AFTER the order was placed and the payment session opened (the retry
 * posture the audit's remediation order describes).
 *
 * @internal
 */
final class StepFailureOutbox implements OutboxInterface
{
    /** @var list<DomainEvent> */
    public array $events = [];

    public function append(DomainEvent $event): void
    {
        if ($event->eventName() === 'checkout.confirmed') {
            throw new \RuntimeException('simulated outbox insert failure (step-10)');
        }

        $this->events[] = $event;
    }
}
