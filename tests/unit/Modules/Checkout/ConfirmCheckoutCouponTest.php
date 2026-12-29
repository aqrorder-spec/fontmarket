<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Checkout;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Modules\Checkout\Application\Commands\ConfirmCheckout;
use Modules\Checkout\Application\Commands\InitiateCheckout;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Enums\CheckoutSessionStatus;
use Modules\Checkout\Domain\Exceptions\CouponNoLongerValid;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Exceptions\CouponExhausted;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;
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
use Tests\Support\Promotion\FakeCartPromotion;
use Tests\Support\Promotion\SpyCouponRedemptionRecorder;
use Tests\Support\TestCase;

/**
 * Coupon lane INSIDE the confirm use case (PRD §6.10 over CHK-002/003):
 * the attached coupon is RE-EVALUATED live against the re-priced order,
 * the discount + full rules snapshot travel into the PlaceOrderRequest
 * (PRD: every promo is stored in the order snapshot), the payment amount
 * is the discounted total, and the redemption row is recorded through
 * the idempotent seam inside the final transaction. A confirm-time
 * refusal is LOUD (CouponNoLongerValid) — the price never changes
 * silently; the buyer removes the coupon or restarts.
 *
 * @covers MKT-002 MKT-004 CHK-002 CHK-003
 */
final class ConfirmCheckoutCouponTest extends TestCase
{
    private const BUYER = 7;

    private InMemoryCheckoutSessionRepository $sessions;

    private SpyOutbox $outbox;

    private FakePlaceOrder $place;

    private FakeInitiatePayment $payment;

    private SpyCouponRedemptionRecorder $recorder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = new InMemoryCheckoutSessionRepository();
        $this->outbox   = new SpyOutbox();
        $this->place    = new FakePlaceOrder();
        $this->payment  = new FakeInitiatePayment();
        $this->recorder = new SpyCouponRedemptionRecorder();
    }

    // ----------------------------------------------------------------
    // Happy path: evaluation -> discounted order + snapshot + redemption
    // ----------------------------------------------------------------

    public function testTheCouponDiscountEntersTheOrderSnapshotAndTheRedemptionIsRecorded(): void
    {
        $view = $this->initiate();
        $this->attachCoupon($view->sessionRef);

        $promotion = new FakeCartPromotion([
            new CouponEvaluation(5, 'SAVE10', 450, [
                'coupon_id'     => 5,
                'code'          => 'SAVE10',
                'discount_type' => 'percentage',
                'discount_value' => 10,
                // F-03: the funding policy rides every evaluation snapshot
                // (Coupon::snapshot() stamps it; the fakes mirror the contract).
                'funding_source' => 'platform',
            ], 'percentage', 10),
        ]);

        $result = $this->confirm($promotion)->handle(self::BUYER, $view->sessionRef);

        self::assertSame(501, $result->orderId);

        // The order placement carries the discounted money + the coupon
        // snapshot (PRD §6.10: stored in the order snapshot).
        $request = $this->place->requests[0];

        self::assertSame(4500, $request->subtotalMinor);
        self::assertSame(450, $request->discountMinor);
        self::assertSame(4050, $request->totalMinor);
        self::assertSame('SAVE10', $request->couponSnapshot['code']);
        self::assertSame('percentage', $request->couponSnapshot['discount_type']);
        self::assertSame(10, $request->couponSnapshot['discount_value']);
        self::assertSame('platform', $request->couponSnapshot['funding_source'], 'F-03: the funding policy rides the immutable order snapshot.');

        // The payment initiation amount is the DISCOUNTED total (PAY-001
        // cross-checks the same number against the order row).
        self::assertSame(4050, $this->paymentRequest()->amountMinor);

        // The redemption row joins the final transaction (idempotent seam).
        self::assertCount(1, $this->recorder->calls);
        self::assertSame(501, $this->recorder->calls[0]['order']);
        self::assertSame(self::BUYER, $this->recorder->calls[0]['buyer']);
        self::assertSame(450, $this->recorder->calls[0]['evaluation']->discountMinor);
    }

    public function testEvaluationRunsAgainstTheLiveRePricedFacts(): void
    {
        $view = $this->initiate();
        $this->attachCoupon($view->sessionRef);

        $promotion = new FakeCartPromotion([
            new CouponEvaluation(5, 'SAVE10', 450, ['funding_source' => 'platform'], 'percentage', 10),
        ]);

        $this->confirm($promotion)->handle(self::BUYER, $view->sessionRef);

        // Live subtotal 4500 (re-priced, never the snapshot trust) and the
        // LIVE license template ids from the revalidated order lines.
        self::assertSame(4500, $promotion->calls[0]['subtotal']);
        self::assertSame([1, 2], $promotion->calls[0]['templates']);
    }

    // ----------------------------------------------------------------
    // F-03 (financial P0 wave): the funding policy must be explicit
    // ----------------------------------------------------------------

    public function testAnUnknownCouponFundingSourceRefusesTheConfirmLoudly(): void
    {
        $view = $this->initiate();
        $this->attachCoupon($view->sessionRef);

        $promotion = new FakeCartPromotion([
            new CouponEvaluation(5, 'SAVE10', 450, ['funding_source' => 'shared-fund'], 'percentage', 10),
        ]);

        $this->expectException(CouponNoLongerValid::class);
        $this->expectExceptionMessage('unsupported funding source');

        $this->confirm($promotion)->handle(self::BUYER, $view->sessionRef);
    }

    // ----------------------------------------------------------------
    // Confirm-time refusal is LOUD
    // ----------------------------------------------------------------

    public function testARefusedCouponFailsTheConfirmLoudly(): void
    {
        $view = $this->initiate();
        $this->attachCoupon($view->sessionRef);

        $promotion = new FakeCartPromotion([], InvalidCoupon::expired());

        try {
            $this->confirm($promotion)->handle(self::BUYER, $view->sessionRef);
            self::fail('Expected a CouponNoLongerValid refusal.');
        } catch (CouponNoLongerValid $refused) {
            self::assertStringContainsString(InvalidCoupon::REASON_EXPIRED, $refused->getMessage());
        }

        // NO order was placed, NO payment initiated, NO redemption, and
        // the session is still 'initiated' — the buyer removes the coupon
        // (or waits out the window) and confirms again.
        self::assertSame([], $this->place->requests);
        self::assertSame([], $this->recorder->calls);

        $stored = $this->sessions->find(1);

        self::assertInstanceOf(CheckoutSession::class, $stored);
        self::assertSame('initiated', $stored->statusValue());
    }

    // ----------------------------------------------------------------
    // No coupon: unchanged behavior + zero redemption traffic
    // ----------------------------------------------------------------

    public function testPlainSessionsStillConfirmWithoutCouponTraffic(): void
    {
        $view = $this->initiate();

        $result = $this->confirm(new FakeCartPromotion([], null))->handle(self::BUYER, $view->sessionRef);

        self::assertSame(501, $result->orderId);

        $request = $this->place->requests[0];

        self::assertSame(0, $request->discountMinor);
        self::assertNull($request->couponSnapshot);
        self::assertSame([], $this->recorder->calls);
    }

    // ----------------------------------------------------------------
    // PM5-REM-01 (PM-AUD-05 PM5-PRO-02): a refused claim places NOTHING
    // ----------------------------------------------------------------

    public function testAClaimRefusalPlacesNoOrderAndOpensNoProviderSession(): void
    {
        $view = $this->initiate();
        $this->attachCoupon($view->sessionRef);

        $promotion = new FakeCartPromotion([
            new CouponEvaluation(5, 'SAVE10', 450, [
                'coupon_id'      => 5,
                'code'           => 'SAVE10',
                'funding_source' => 'platform',
            ], 'percentage', 10),
        ]);

        // The claim re-verifies the limits against the LOCKING counts and a
        // concurrent confirm took the last slot. The probe row is written
        // inside the claim — the boundary's rollback must erase it.
        $this->recorder->refuse     = CouponExhausted::globalExhausted();
        $this->recorder->probeCode  = 'PM5-PROBE-' . bin2hex(random_bytes(4));

        try {
            $this->confirm($promotion)->handle(self::BUYER, $view->sessionRef);

            self::fail('A refused claim is a loud confirm-time refusal.');
        } catch (CouponNoLongerValid $refused) {
            // The claim runs INSIDE the placement boundary (the fake place
            // seam records the attempt — the real seam's insert rides the
            // same transaction, which the erased probe row proves), and the
            // refusal surfaces BEFORE any provider session is opened.
            self::assertSame(1, $this->recorder->depthAtRecord, 'The claim runs inside an open transaction.');
            self::assertSame(0, db()->table('coupons')->where('code', $this->recorder->probeCode)->countAllResults(), 'A row written inside the refused boundary is rolled back with the placement.');
            self::assertSame([], $this->payment->requests, 'No provider session is opened for a refused claim.');
            self::assertSame(CheckoutSessionStatus::INITIATED->value, $this->sessions->findByRefAndBuyer($view->sessionRef, self::BUYER)?->statusValue, 'The session stays initiated for a retry without the coupon.');
        }
    }

    // ----------------------------------------------------------------
    // Fixture helpers
    // ----------------------------------------------------------------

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

    private function confirm(
        FakeCartPromotion $promotion,
        ?\Modules\Promotion\Application\Contracts\CouponRedemptionRecorderInterface $recorder = null,
    ): ConfirmCheckout {
        return new ConfirmCheckout(
            $this->sessions,
            new StubProductPricingQuery([
                101 => [StubProductPricingQuery::option(101, ['id' => 21, 'templateId' => 1, 'name' => 'Desktop License'])],
                102 => [StubProductPricingQuery::option(102, ['id' => 22, 'templateId' => 2, 'name' => 'Webfont License'])],
            ]),
            new StubCheckoutProductProjection([
                101 => StubCheckoutProductProjection::row(),
                102 => StubCheckoutProductProjection::row([
                    'slug'               => 'second-font',
                    'displayName'        => 'Second Font',
                    'basePrice'          => 1000,
                    'creatorId'          => 9,
                    'creatorDisplayName' => 'Second Foundry',
                ]),
            ]),
            new StubLicenseOptionQuery([
                1 => StubLicenseOptionQuery::template(['id' => 1, 'name' => 'Desktop License']),
                2 => StubLicenseOptionQuery::template(['id' => 2, 'name' => 'Webfont License']),
            ]),
            new StubCheckoutAssetVersionResolver([101 => 301]),
            $this->place,
            $this->payment,
            // session-17 P0: default fake-route capability (marketplace
            // set) — the coupon lanes stay green WITH the preflight.
            new StubProviderCapabilityQuery(),
            $this->authorizer(),
            $this->outbox,
            $promotion,
            $recorder ?? $this->recorder,
        );
    }

    /**
     * Attach a coupon to the session through the REAL apply command with
     * a passing evaluation (450 = 10% of 4500).
     */
    private function attachCoupon(string $sessionRef): void
    {
        $apply = new \Modules\Checkout\Application\Commands\ApplyCouponToCheckout(
            $this->sessions,
            new FakeCartPromotion([
                new CouponEvaluation(5, 'SAVE10', 450, ['funding_source' => 'platform'], 'percentage', 10),
            ]),
            $this->authorizer(),
            new \Modules\Checkout\Application\Queries\CheckoutSessionQuery(
                $this->sessions,
                static fn (int $orderId): ?object => null,
            ),
        );

        $apply->handle(self::BUYER, $sessionRef, 'SAVE10');
    }

    private function paymentRequest(): \Modules\Payment\Application\DTO\InitiatePaymentRequest
    {
        return $this->payment->requests[0];
    }

    private function authorizer(): Authorizer
    {
        return Authorizer::forActor(
            $this->actorContext(self::BUYER, ['buyer'], [Permissions::CHECKOUT_EXECUTE]),
        );
    }

    // ----------------------------------------------------------------
    // MKT-001 (wave 3): the claim-time exhaustion — the buyer gets the
    // SAME loud confirm-time refusal when a concurrent confirm takes the
    // last coupon slot inside the boundary.
    // ----------------------------------------------------------------

    public function testAClaimExhaustedCouponSurfacesTheLoudRefusal(): void
    {
        $view = $this->initiate();
        $this->attachCoupon($view->sessionRef);

        $promotion = new FakeCartPromotion([
            new CouponEvaluation(5, 'SAVE10', 450, ['funding_source' => 'platform'], 'percentage', 10),
        ]);

        // The recorder double that plays the CLAIM's refusal (MKT-001, wave
        // 3): the seam contract throws CouponExhausted from inside the
        // confirm boundary — the real recorder does this when the locking
        // counts find the last slot taken (CouponClaimTest).
        $exhaustedRecorder = new class () implements \Modules\Promotion\Application\Contracts\CouponRedemptionRecorderInterface {
            public array $calls = [];

            public function record(\Modules\Promotion\Application\DTO\CouponEvaluation $evaluation, int $orderId, int $buyerId): void
            {
                $this->calls[] = ['order' => $orderId, 'buyer' => $buyerId];

                throw \Modules\Promotion\Domain\Exceptions\CouponExhausted::globalExhausted();
            }
        };

        try {
            $this->confirm($promotion, $exhaustedRecorder)->handle(self::BUYER, $view->sessionRef);

            self::fail('The claim-time exhaustion must surface the loud buyer-safe refusal.');
        } catch (\Modules\Checkout\Domain\Exceptions\CouponNoLongerValid $refused) {
            self::assertStringContainsString('global_exhausted', $refused->getMessage());
            self::assertStringContainsString('remove it and confirm again', $refused->getMessage());
        }
    }
}
