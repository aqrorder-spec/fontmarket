<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Checkout;

use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\State\InvalidTransitionException;
use Modules\Checkout\Application\Commands\ApplyCouponToCheckout;
use Modules\Checkout\Application\Commands\InitiateCheckout;
use Modules\Checkout\Application\Commands\RemoveCouponFromCheckout;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Application\Queries\CheckoutSessionQuery;
use Modules\Checkout\Domain\Entities\CheckoutSession;
use Modules\Checkout\Domain\Exceptions\CheckoutSessionNotFound;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;
use RuntimeException;
use Tests\Support\Checkout\FakePaymentStatusQuery;
use Tests\Support\Checkout\FixedClock;
use Tests\Support\Checkout\InMemoryCheckoutSessionRepository;
use Tests\Support\Checkout\SpyOutbox;
use Tests\Support\Checkout\StubCartReadQuery;
use Tests\Support\Promotion\FakeCartPromotion;
use Tests\Support\TestCase;

/**
 * Coupon apply/remove use cases (PRD §6.10 MKT over the checkout session):
 * the server-side evaluation verdict becomes the session's coupon code +
 * re-derived display totals; refusal leaves the session untouched;
 * removal is idempotent; only 'initiated' sessions accept coupon state
 * changes; the buyer scope is the IDOR floor.
 *
 * @covers MKT-001 MKT-002 CHK-002
 */
final class CheckoutCouponCommandsTest extends TestCase
{
    private const BUYER = 7;
    private const FOREIGN = 9;

    private InMemoryCheckoutSessionRepository $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = new InMemoryCheckoutSessionRepository();
    }

    // ----------------------------------------------------------------
    // Apply lane
    // ----------------------------------------------------------------

    public function testApplyStoresTheCodeAndReDerivesDisplayTotals(): void
    {
        $sessionRef = $this->initiate()->sessionRef;

        $view = $this->apply($sessionRef, $this->promotion(450))->handle(self::BUYER, $sessionRef, 'SAVE10');

        self::assertSame('SAVE10', $view->couponCode);
        self::assertSame(450, $view->discountMinor);
        self::assertSame(4495, $view->totalMinor);
        self::assertSame(445, $view->taxMinor, 'The display tax follows the discounted base (the 11% owner-supplied rate, floor).');
        self::assertSame(4500, $view->subtotalMinor, 'The snapshot subtotal is never rewritten');

        $stored = $this->sessions->find(1);

        self::assertInstanceOf(CheckoutSession::class, $stored);
        self::assertSame('SAVE10', $stored->couponCode);
        self::assertSame(450, $stored->discountMinor);
        self::assertSame(4495, $stored->totalMinor);
    }

    public function testApplyEvaluatesAgainstTheSnapshotFacts(): void
    {
        $sessionRef = $this->initiate()->sessionRef;

        $promotion = $this->promotion(450);

        $this->apply($sessionRef, $promotion)->handle(self::BUYER, $sessionRef, 'SAVE10');

        // Stub cart: 2500 x1 + 1000 x2 -> subtotal 4500; template ids
        // 301/302 (the snapshot now carries the cart's template ids —
        // zero extra reads to evaluate eligibility).
        self::assertSame('SAVE10', $promotion->calls[0]['code']);
        self::assertSame(self::BUYER, $promotion->calls[0]['buyer']);
        self::assertSame(4500, $promotion->calls[0]['subtotal']);
        self::assertSame([301, 302], $promotion->calls[0]['templates']);
    }

    public function testRefusedCouponLeavesTheSessionUntouched(): void
    {
        $sessionRef = $this->initiate()->sessionRef;

        $refusal = InvalidCoupon::expired();

        try {
            $this->apply($sessionRef, $this->promotion(null, $refusal))->handle(self::BUYER, $sessionRef, 'GONE');
            self::fail('Expected an InvalidCoupon refusal.');
        } catch (InvalidCoupon $refused) {
            self::assertSame(InvalidCoupon::REASON_EXPIRED, $refused->reason);
        }

        $stored = $this->sessions->find(1);

        self::assertInstanceOf(CheckoutSession::class, $stored);
        self::assertNull($stored->couponCode);
        self::assertSame(0, $stored->discountMinor);
        self::assertSame(4995, $stored->totalMinor);
    }

    public function testConfirmedSessionsNeverAcceptCoupons(): void
    {
        $this->sessions->insert(CheckoutSession::fromRow([
            'session_ref'    => 'CO-ConfirmedCoupon00001',
            'buyer_id'       => self::BUYER,
            'cart_snapshot'  => '{"items":[],"subtotal_minor":0,"currency":"USD","item_count":0}',
            'currency'       => 'USD',
            'subtotal_minor' => 0,
            'total_minor'    => 0,
            'status'         => 'confirmed',
            'idempotency_key' => 'coupon-confirmed-key',
            'expires_at'     => '2026-12-19 12:00:00',
        ]));

        $this->expectException(InvalidTransitionException::class);

        $this->apply('CO-ConfirmedCoupon00001', $this->promotion(450))->handle(self::BUYER, 'CO-ConfirmedCoupon00001', 'SAVE10');
    }

    public function testForeignBuyerGetsTheIndistinguishableNotFound(): void
    {
        $sessionRef = $this->initiate()->sessionRef;

        $this->expectException(CheckoutSessionNotFound::class);

        $this->apply($sessionRef, $this->promotion(450))->handle(self::FOREIGN, $sessionRef, 'SAVE10');
    }

    public function testPermissionFloorFiresBeforeAnyEvaluation(): void
    {
        $sessionRef = $this->initiate()->sessionRef;

        $this->expectException(AuthorizationDeniedException::class);

        $this->apply($sessionRef, $this->promotion(450), [Permissions::ORDERS_SELF_READ])
            ->handle(self::BUYER, $sessionRef, 'SAVE10');
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-PRO-04f): the coupon write runs under ONE
     * AtomicTransaction boundary — a repository write that fails mid-flight
     * leaves the session WHOLE (no partial coupon column landed).
     */
    public function testAFailedCouponWriteLeavesTheSessionWhole(): void
    {
        $sessionRef = $this->initiate()->sessionRef;

        $sessions = new FailingWriteSessionRepository($this->sessions);

        $command = new ApplyCouponToCheckout(
            $sessions,
            $this->promotion(450),
            Authorizer::forActor($this->actorContext(self::BUYER, ['buyer'], [Permissions::CHECKOUT_EXECUTE])),
            new CheckoutSessionQuery($sessions, static fn (int $orderId): ?object => null),
        );

        try {
            $command->handle(self::BUYER, $sessionRef, 'SAVE10');
            self::fail('The failed session write must propagate.');
        } catch (RuntimeException $failure) {
            self::assertSame('updateCoupon exploded (boundary lane)', $failure->getMessage());
        }

        // The session carries no coupon: the write never landed.
        $stored = $this->sessions->find(1);

        self::assertInstanceOf(CheckoutSession::class, $stored);
        self::assertNull($stored->couponCode);
        self::assertSame(0, $stored->discountMinor);
        self::assertSame(4995, $stored->totalMinor);
    }

    // ----------------------------------------------------------------
    // Remove lane
    // ----------------------------------------------------------------

    public function testRemoveResetsTheDiscountToTheDefault(): void
    {
        $sessionRef = $this->initiate()->sessionRef;

        $this->apply($sessionRef, $this->promotion(450))->handle(self::BUYER, $sessionRef, 'SAVE10');

        $view = $this->remove($sessionRef)->handle(self::BUYER, $sessionRef);

        self::assertNull($view->couponCode);
        self::assertSame(0, $view->discountMinor);
        self::assertSame(4995, $view->totalMinor);
    }

    public function testRemoveWithoutACouponIsAnIdempotentNoOp(): void
    {
        $sessionRef = $this->initiate()->sessionRef;

        $view = $this->remove($sessionRef)->handle(self::BUYER, $sessionRef);

        self::assertNull($view->couponCode);
        self::assertSame(4995, $view->totalMinor);
    }

    // ----------------------------------------------------------------
    // Fixture helpers
    // ----------------------------------------------------------------

    private function initiate(): CheckoutSessionView
    {
        $initiate = new InitiateCheckout(
            $this->sessions,
            StubCartReadQuery::cart(),
            Authorizer::forActor($this->actorContext(self::BUYER, ['buyer'], [Permissions::CHECKOUT_EXECUTE])),
            new SpyOutbox(),
            new FixedClock(),
        );

        return $initiate->handle(self::BUYER);
    }

    private function apply(string $sessionRef, FakeCartPromotion $promotion, array $permissions = [Permissions::CHECKOUT_EXECUTE]): ApplyCouponToCheckout
    {
        return new ApplyCouponToCheckout(
            $this->sessions,
            $promotion,
            Authorizer::forActor($this->actorContext(self::BUYER, ['buyer'], $permissions)),
            new CheckoutSessionQuery($this->sessions, static fn (int $orderId): ?object => null),
        );
    }

    private function remove(string $sessionRef): RemoveCouponFromCheckout
    {
        return new RemoveCouponFromCheckout(
            $this->sessions,
            Authorizer::forActor($this->actorContext(self::BUYER, ['buyer'], [Permissions::CHECKOUT_EXECUTE])),
            new CheckoutSessionQuery($this->sessions, static fn (int $orderId): ?object => null),
        );
    }

    private function promotion(?int $discountMinor, ?InvalidCoupon $refusal = null): FakeCartPromotion
    {
        $verdicts = $discountMinor === null ? [] : [
            new CouponEvaluation(
                5,
                'SAVE10',
                $discountMinor,
                ['coupon_id' => 5, 'code' => 'SAVE10'],
                'percentage',
                10,
            ),
        ];

        return new FakeCartPromotion($verdicts, $refusal);
    }
}

/**
 * PM5-REM-02 boundary lane double: WRAPS the shared in-memory repository
 * (the fake is final — the 530febb lesson); every read delegates, the
 * coupon WRITE dies (the mid-flight repository failure the
 * AtomicTransaction discipline must survive untouched).
 */
final class FailingWriteSessionRepository implements \Modules\Checkout\Domain\Contracts\CheckoutSessionRepositoryInterface
{
    public function __construct(private readonly InMemoryCheckoutSessionRepository $inner)
    {
    }

    public function find(int $sessionId): ?CheckoutSession
    {
        return $this->inner->find($sessionId);
    }

    public function findByRefAndBuyer(string $sessionRef, int $buyerId): ?CheckoutSession
    {
        return $this->inner->findByRefAndBuyer($sessionRef, $buyerId);
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?CheckoutSession
    {
        return $this->inner->findByIdempotencyKey($idempotencyKey);
    }

    public function insert(CheckoutSession $session): CheckoutSession
    {
        return $this->inner->insert($session);
    }

    public function updateStatus(
        int $sessionId,
        \Modules\Checkout\Domain\Enums\CheckoutSessionStatus $expectedFrom,
        \Modules\Checkout\Domain\Enums\CheckoutSessionStatus $to,
        ?int $orderId = null,
        ?string $paymentAttemptRef = null,
    ): bool {
        return $this->inner->updateStatus($sessionId, $expectedFrom, $to, $orderId, $paymentAttemptRef);
    }

    public function updateCoupon(
        int $sessionId,
        \Modules\Checkout\Domain\Enums\CheckoutSessionStatus $expectedFrom,
        string $couponCode,
        int $discountMinor,
        int $taxMinor,
        int $totalMinor,
    ): bool {
        throw new RuntimeException('updateCoupon exploded (boundary lane)');
    }

    public function clearCoupon(
        int $sessionId,
        \Modules\Checkout\Domain\Enums\CheckoutSessionStatus $expectedFrom,
        int $discountMinor,
        int $taxMinor,
        int $totalMinor,
    ): bool {
        return $this->inner->clearCoupon($sessionId, $expectedFrom, $discountMinor, $taxMinor, $totalMinor);
    }

    public function listExpired(\DateTimeImmutable $now, int $limit): array
    {
        return $this->inner->listExpired($now, $limit);
    }
}
