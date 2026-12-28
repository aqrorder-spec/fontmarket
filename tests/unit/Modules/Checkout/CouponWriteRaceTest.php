<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Checkout;

use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\State\InvalidTransitionException;
use Modules\Checkout\Application\Commands\ApplyCouponToCheckout;
use Modules\Checkout\Application\Commands\InitiateCheckout;
use Modules\Checkout\Application\DTO\CheckoutSessionView;
use Modules\Checkout\Application\Queries\CheckoutSessionQuery;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Tests\Support\Checkout\FixedClock;
use Tests\Support\Checkout\InMemoryCheckoutSessionRepository;
use Tests\Support\Checkout\SpyOutbox;
use Tests\Support\Checkout\StubCartReadQuery;
use Tests\Support\TestCase;

/**
 * PM1-CHK-01 remediation lane (PM-AUD-01 finding, 2026-12-28): a coupon
 * apply racing a confirm can land coupon_code/discount_minor/total_minor
 * on a row whose status JUST left initiated — the pre-check passes (the
 * session loaded initiated), the confirm lands mid-flight, then the
 * unconditional write stomps the dead session's display columns.
 *
 * This lane stages the exact interleaving through the frozen Promotion
 * seam: the promotion double's evaluate() call sits BETWEEN the
 * command's status pre-check and the repository write, and it moves the
 * row to 'confirmed' there (the concurrent confirm landing). The
 * remediated command must surface the typed transition failure and the
 * write must never land.
 *
 * RED against the 2026-12-28 baseline: the write lands silently — that
 * failure IS the finding.
 *
 * @covers PM1-CHK-01
 */
final class CouponWriteRaceTest extends TestCase
{
    private const BUYER = 7;

    private InMemoryCheckoutSessionRepository $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sessions = new InMemoryCheckoutSessionRepository();
    }

    public function testACouponApplyRacingAConfirmSurfacesTheTypedFailureAndMovesNothing(): void
    {
        $sessionRef = $this->initiate();

        // The mid-flight confirm: the promotion seam fires BETWEEN the
        // command's initiated pre-check and the repository write.
        $racingPromotion = new ConfirmingMidEvaluation($this->sessions);
        $command         = $this->apply($racingPromotion);

        try {
            $command->handle(self::BUYER, $sessionRef, 'SAVE10');
            self::fail('Expected the typed transition failure for the raced session.');
        } catch (InvalidTransitionException $raced) {
            self::assertSame('confirmed', $raced->from);
        }

        $stored = $this->sessions->find(1);

        self::assertNotNull($stored);
        self::assertNull($stored->couponCode, 'The raced session\'s coupon_code is never written.');
        self::assertSame(0, $stored->discountMinor, 'The raced session\'s discount is never written.');
        self::assertSame('confirmed', $stored->statusValue(), 'The concurrent confirm stands.');
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    private function initiate(): string
    {
        $initiate = new InitiateCheckout(
            $this->sessions,
            StubCartReadQuery::cart(),
            Authorizer::forActor($this->actorContext(self::BUYER, ['buyer'], [Permissions::CHECKOUT_EXECUTE])),
            new SpyOutbox(),
            new FixedClock(),
        );

        return $initiate->handle(self::BUYER)->sessionRef;
    }

    private function apply(object $promotion): ApplyCouponToCheckout
    {
        return new ApplyCouponToCheckout(
            $this->sessions,
            $promotion,
            Authorizer::forActor($this->actorContext(self::BUYER, ['buyer'], [Permissions::CHECKOUT_EXECUTE])),
            new CheckoutSessionQuery($this->sessions, static fn (int $orderId): ?object => null),
        );
    }
}

/**
 * Promotion seam double (test infrastructure only): answers a valid
 * verdict AND lands the concurrent confirm mid-evaluation — the raced
 * interleaving the lane asserts against.
 */
final class ConfirmingMidEvaluation implements \Modules\Promotion\Application\Contracts\CartPromotionInterface
{
    public function __construct(private readonly InMemoryCheckoutSessionRepository $sessions)
    {
    }

    public function evaluate(
        string $code,
        int $buyerId,
        int $subtotalMinor,
        array $licenseTemplateIds,
    ): \Modules\Promotion\Application\DTO\CouponEvaluation {
        // The concurrent confirm lands RIGHT NOW — between the apply
        // command's status pre-check and its repository write.
        $this->sessions->rows[1]['status'] = 'confirmed';

        return new CouponEvaluation(
            5,
            'SAVE10',
            450,
            ['coupon_id' => 5, 'code' => 'SAVE10', 'funding_source' => 'platform'],
            'fixed',
            450,
        );
    }
}
