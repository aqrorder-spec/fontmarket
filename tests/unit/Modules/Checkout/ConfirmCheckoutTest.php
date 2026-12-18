<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Checkout;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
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
use Modules\Checkout\Infrastructure\OrderPlacementProvider;
use Modules\Checkout\Infrastructure\PaymentProvider;
use Modules\Order\Application\Contracts\PlaceOrderInterface;
use Modules\Order\Application\DTO\PlaceOrderRequest;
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
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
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
        $this->assertSame(4500, $view->totalMinor);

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
        self::assertSame(5000, $request->totalMinor);

        // The payment handoff carries the LIVE total, not the stale one.
        self::assertSame(5000, $this->paymentRequest()->amountMinor);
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
        self::assertSame(2000, $request->totalMinor);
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
        self::assertSame(0, $request->taxMinor);
        self::assertSame(4500, $request->totalMinor);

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
        self::assertSame(2500, $first->totalMinor);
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
        self::assertSame(4500, $request->totalMinor);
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
        // Parallel-wave safety: the Payment module registrar is not merged
        // in this branch — the guarded provider must say so, not no-op.
        self::assertFalse(PaymentProvider::paymentModuleInstalled());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Payment module services');

        PaymentProvider::initiatePayment();
    }

    public function testGuardedPaymentStatusQueryFailsLoudWhileTheSiblingModuleIsAbsent(): void
    {
        $this->expectException(\RuntimeException::class);

        PaymentProvider::paymentStatusQuery();
    }

    public function testGuardedOrderPlacementProviderResolvesTheMergedModule(): void
    {
        // The Order module IS merged in this branch: the guarded provider
        // resolves the frozen placement seam.
        $placement = OrderPlacementProvider::placeOrder();

        self::assertInstanceOf(PlaceOrderInterface::class, $placement);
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
        self::assertSame(4500, $instruction->amountMinor);
        self::assertSame('USD', $instruction->currency);
        self::assertSame('/checkout/' . $view->sessionRef . '/return', $instruction->returnUrl);
        self::assertSame('/checkout/' . $view->sessionRef, $instruction->cancelUrl);
        self::assertMatchesRegularExpression('/^[0-9A-Za-z]{22}$/', $instruction->idempotencyKey);
        self::assertNotSame($this->sessions->find(1)->idempotencyKey, $instruction->idempotencyKey);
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
                'total_minor' => 4500,
                'currency'    => 'USD',
            ],
            $event->payload(),
        );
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

        return new ConfirmCheckout(
            $this->sessions,
            new StubProductPricingQuery($optionsByProduct),
            new StubCheckoutProductProjection($identityMap),
            new StubLicenseOptionQuery([
                1 => StubLicenseOptionQuery::template(['id' => 1, 'name' => 'Desktop License']),
                2 => StubLicenseOptionQuery::template(['id' => 2, 'name' => 'Webfont License']),
            ]),
            new StubCheckoutAssetVersionResolver($versionByProduct),
            $this->place = new FakePlaceOrder($placeReplayed),
            $this->payment = new FakeInitiatePayment(),
            $this->authorizer(),
            $this->outbox,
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
