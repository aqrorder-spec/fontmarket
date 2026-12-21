<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Promotion;

use InvalidArgumentException;
use Modules\Promotion\Application\Commands\EvaluateCoupon;
use Modules\Promotion\Domain\Entities\Coupon;
use Modules\Promotion\Domain\Enums\DiscountType;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;
use Tests\Support\Checkout\FixedClock;
use Tests\Support\Promotion\InMemoryCouponRedemptionRepository;
use Tests\Support\Promotion\InMemoryCouponRepository;
use Tests\Support\TestCase;

/**
 * Server-side coupon evaluation use case (PRD §6.10 MKT: "Setiap promo
 * harus tervalidasi server-side"): the FIXED rule order (identity ->
 * window -> global limit -> per-user limit -> min cart -> eligible
 * licenses), the refusal reasons, the integer minor-unit discount math
 * (percentage floor division; fixed capped at the subtotal) and the
 * immutable order snapshot payload.
 *
 * @covers MKT-001 MKT-002 MKT-003
 */
final class CouponEvaluationTest extends TestCase
{
    private const BUYER = 7;

    private InMemoryCouponRepository $coupons;

    private InMemoryCouponRedemptionRepository $redemptions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->redemptions = new InMemoryCouponRedemptionRepository();
        $this->coupons     = new InMemoryCouponRepository($this->redemptions);
    }

    // ----------------------------------------------------------------
    // Identity floor (unknown and inactive are indistinguishable)
    // ----------------------------------------------------------------

    public function testUnknownCodeIsRefusedAsNotFound(): void
    {
        $this->refusalIs('GHOST', InvalidCoupon::REASON_NOT_FOUND);
    }

    public function testInactiveCodeIsRefusedAsNotFound(): void
    {
        $this->seed(['code' => 'OFF', 'is_active' => 0]);

        $this->refusalIs('OFF', InvalidCoupon::REASON_NOT_FOUND);
    }

    // ----------------------------------------------------------------
    // Validity window (MKT-002)
    // ----------------------------------------------------------------

    public function testFutureWindowIsRefusedAsNotStarted(): void
    {
        $this->seed(['code' => 'FUT', 'starts_at' => '2026-12-22 12:00:00']);

        $this->refusalIs('FUT', InvalidCoupon::REASON_NOT_STARTED);
    }

    public function testPastWindowIsRefusedAsExpired(): void
    {
        $this->seed(['code' => 'PAST', 'ends_at' => '2026-12-20 12:00:00']);

        $this->refusalIs('PAST', InvalidCoupon::REASON_EXPIRED);
    }

    // ----------------------------------------------------------------
    // Usage limits (MKT-002 — counted PLACED orders)
    // ----------------------------------------------------------------

    public function testGlobalLimitRefusesWhenReached(): void
    {
        $id = $this->seed(['code' => 'LIM', 'usage_limit_global' => 2]);

        $this->redeem($id, 91);
        $this->redeem($id, 92);

        $this->refusalIs('LIM', InvalidCoupon::REASON_GLOBAL_EXHAUSTED);
    }

    public function testPerUserLimitRefusesOnlyThatUser(): void
    {
        $id = $this->seed(['code' => 'USER', 'usage_limit_per_user' => 1]);

        $this->redeem($id, self::BUYER);

        // The SAME buyer is refused...
        $this->refusalIs('USER', InvalidCoupon::REASON_USER_EXHAUSTED);

        // ...another buyer still passes the gate.
        $evaluation = $this->evaluate('USER', 99, 4500, [301]);

        self::assertSame(450, $evaluation->discountMinor);
    }

    // ----------------------------------------------------------------
    // Minimum cart amount (MKT-003)
    // ----------------------------------------------------------------

    public function testBelowMinimumCartIsRefused(): void
    {
        $this->seed(['code' => 'MIN', 'min_cart_amount_minor' => 5000]);

        $this->refusalIs('MIN', InvalidCoupon::REASON_BELOW_MIN_CART, 4999, [301]);
    }

    // ----------------------------------------------------------------
    // Eligible license templates (MKT-003)
    // ----------------------------------------------------------------

    public function testNoEligibleLineIsRefused(): void
    {
        $this->seed(['code' => 'ELG', 'eligible_license_templates' => [301]]);

        $this->refusalIs('ELG', InvalidCoupon::REASON_NO_ELIGIBLE, 4500, [302, 303]);
    }

    public function testEligibleIntersectionPasses(): void
    {
        $this->seed(['code' => 'ELG', 'eligible_license_templates' => [301, 305]]);

        $evaluation = $this->evaluate('ELG', self::BUYER, 4500, [302, 301]);

        self::assertSame(450, $evaluation->discountMinor);
    }

    public function testUnrestrictedCouponAppliesToAnyLicense(): void
    {
        $this->seed(['code' => 'ANY']);

        $evaluation = $this->evaluate('ANY', self::BUYER, 4500, [302]);

        self::assertSame(450, $evaluation->discountMinor);
    }

    // ----------------------------------------------------------------
    // Discount math (MKT-001 — integer minor units only)
    // ----------------------------------------------------------------

    public function testPercentageUsesIntegerFloorDivision(): void
    {
        $this->seed(['code' => 'PCT', 'discount_value' => 10]);

        // 10% of 4499 = 449.9 -> 449 (floor), never float drift.
        $evaluation = $this->evaluate('PCT', self::BUYER, 4499, [301]);

        self::assertSame(449, $evaluation->discountMinor);
    }

    public function testFixedDiscountAppliesVerbatim(): void
    {
        $this->seed([
            'code'           => 'FIX',
            'discount_type'  => 'fixed',
            'discount_value' => 1000,
        ]);

        $evaluation = $this->evaluate('FIX', self::BUYER, 4500, [301]);

        self::assertSame(1000, $evaluation->discountMinor);
    }

    public function testFixedDiscountIsCappedAtTheSubtotal(): void
    {
        $this->seed([
            'code'           => 'BIG',
            'discount_type'  => 'fixed',
            'discount_value' => 9999,
        ]);

        $evaluation = $this->evaluate('BIG', self::BUYER, 4500, [301]);

        self::assertSame(4500, $evaluation->discountMinor, 'An order total can never go negative.');
    }

    // ----------------------------------------------------------------
    // Order snapshot payload (PRD §6.10: stored in the order snapshot)
    // ----------------------------------------------------------------

    public function testEvaluationCarriesTheFullRuleSnapshot(): void
    {
        $id = $this->seed([
            'code'                 => 'SNAP',
            'discount_value'       => 10,
            'usage_limit_global'   => 100,
            'usage_limit_per_user' => 2,
            'min_cart_amount_minor' => 1000,
            'eligible_license_templates' => [301],
            'starts_at'            => '2026-12-01 00:00:00',
            'ends_at'              => '2026-12-31 23:59:59',
        ]);

        $evaluation = $this->evaluate('SNAP', self::BUYER, 4500, [301, 302]);

        self::assertSame($id, $evaluation->couponId);
        self::assertSame('SNAP', $evaluation->code);
        self::assertSame('percentage', $evaluation->discountType);
        self::assertSame(10, $evaluation->discountValue);

        self::assertSame('SNAP', $evaluation->snapshot['code']);
        self::assertSame('percentage', $evaluation->snapshot['discount_type']);
        self::assertSame(10, $evaluation->snapshot['discount_value']);
        self::assertSame(100, $evaluation->snapshot['usage_limit_global']);
        self::assertSame(2, $evaluation->snapshot['usage_limit_per_user']);
        self::assertSame(1000, $evaluation->snapshot['min_cart_amount_minor']);
        self::assertSame([301], $evaluation->snapshot['eligible_template_ids']);
        self::assertSame('2026-12-01 00:00:00', $evaluation->snapshot['starts_at']);
        self::assertSame('2026-12-31 23:59:59', $evaluation->snapshot['ends_at']);
    }

    public function testTypedCodeCaseNeverMatters(): void
    {
        $this->seed(['code' => 'CASE']);

        $evaluation = $this->evaluate('cAsE', self::BUYER, 4500, [301]);

        self::assertSame('CASE', $evaluation->code);
    }

    // ----------------------------------------------------------------
    // Entity shape floor (admin authoring invariants)
    // ----------------------------------------------------------------

    public function testPercentageOutsideOneToHundredIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Coupon::draft('BAD', DiscountType::PERCENTAGE, 0, null, null, null, null, null, null);
    }

    public function testWindowThatEndsBeforeItStartsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Coupon::draft('WIN', DiscountType::PERCENTAGE, 10, null, null, null, null, '2026-12-31 00:00:00', '2026-12-01 00:00:00');
    }

    public function testCodeOutsideTheGrammarIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Coupon::draft('bad code', DiscountType::PERCENTAGE, 10, null, null, null, null, null, null);
    }

    // ----------------------------------------------------------------

    /**
     * @param array<string, mixed> $overrides
     */
    private function seed(array $overrides): int
    {
        $row = array_merge([
            'code'          => 'SEED',
            'discount_type' => 'percentage',
            'discount_value' => 10,
            'is_active'     => 1,
        ], $overrides);

        $stored = $this->coupons->insert(Coupon::draft(
            (string) $row['code'],
            DiscountType::from((string) $row['discount_type']),
            (int) $row['discount_value'],
            $row['usage_limit_global'] ?? null,
            $row['usage_limit_per_user'] ?? null,
            $row['min_cart_amount_minor'] ?? null,
            isset($row['eligible_license_templates']) && is_array($row['eligible_license_templates'])
                ? $row['eligible_license_templates']
                : null,
            $row['starts_at'] ?? null,
            $row['ends_at'] ?? null,
            (bool) ($row['is_active'] ?? true),
        ));

        // UpdateActive seam when the seed needs the inactive state.
        if (! (bool) ($row['is_active'] ?? true)) {
            $this->coupons->updateActive((int) $stored->id, false);
        }

        return (int) $stored->id;
    }

    private function redeem(int $couponId, int $buyerId): void
    {
        $this->redemptions->insert(
            \Modules\Promotion\Domain\Entities\CouponRedemption::record(
                $couponId,
                900 + count($this->redemptions->rows),
                $buyerId,
                'SEED',
                450,
                '{}',
            ),
        );
    }

    private function evaluate(string $code, int $buyer, int $subtotal, array $templates): \Modules\Promotion\Application\DTO\CouponEvaluation
    {
        return $this->command()->evaluate($code, $buyer, $subtotal, $templates);
    }

    /**
     * @param list<int> $templates
     */
    private function refusalIs(string $code, string $reason, int $subtotal = 4500, array $templates = [301]): void
    {
        try {
            $this->command()->evaluate($code, self::BUYER, $subtotal, $templates);

            self::fail(sprintf('Expected an InvalidCoupon refusal with reason %s.', $reason));
        } catch (InvalidCoupon $refused) {
            self::assertSame($reason, $refused->reason);
        }
    }

    private function command(): EvaluateCoupon
    {
        return new EvaluateCoupon($this->coupons, new FixedClock('2026-12-21 12:00:00'));
    }
}
