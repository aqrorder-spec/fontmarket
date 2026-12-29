<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Promotion;

use Modules\Promotion\Application\Commands\RecordCouponRedemption;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Domain\Entities\Coupon;
use Modules\Promotion\Domain\Exceptions\CouponExhausted;
use Tests\Support\Promotion\InMemoryCouponRedemptionRepository;
use Tests\Support\Promotion\InMemoryCouponRepository;
use Tests\Support\TestCase;

/**
 * The coupon CLAIM (audit MKT-001, wave 3): the redemption recorder is
 * the authoritative, race-free usage-limit gate — inside the caller's
 * open transaction it re-verifies the limits through the coupon row lock
 * and the locking counts, refusing loudly when a concurrent confirm's
 * redemption took the last slot.
 *
 * @covers MKT-001
 */
final class CouponClaimTest extends TestCase
{
    private InMemoryCouponRedemptionRepository $redemptions;

    private InMemoryCouponRepository $coupons;

    private Coupon $coupon;

    protected function setUp(): void
    {
        parent::setUp();

        $this->redemptions = new InMemoryCouponRedemptionRepository();
        $this->coupons     = new InMemoryCouponRepository($this->redemptions);

        $this->coupon = $this->coupons->insert(Coupon::fromRow([
            'id'                => 0,
            'code'              => 'LASTSLOT1',
            'discount_type'     => 'fixed',
            'discount_value'    => 450,
            'usage_limit_global' => 10,
            'usage_limit_per_user' => 1,
            'min_cart_amount_minor' => null,
            'eligible_template_ids' => null,
            'starts_at'         => null,
            'ends_at'           => null,
            'is_active'         => 1,
            'created_at'        => '2026-12-21 12:00:00',
            'updated_at'        => '2026-12-21 12:00:00',
        ]));
    }

    public function testTheClaimRecordsTheRedemptionWhenTheSlotIsOpen(): void
    {
        $this->recorder()->record($this->evaluation(), 901, 7);

        $this->assertCount(1, $this->redemptions->rows);
        $this->assertSame(901, (int) $this->redemptions->rows[0]['order_id']);
    }

    public function testTheClaimRefusesWhenTheGlobalSlotIsTaken(): void
    {
        // A tighter coupon: ONE global slot overall.
        $this->coupon = $this->coupons->insert(Coupon::fromRow([
            'id'                => 0,
            'code'              => 'LASTSLOT1',
            'discount_type'     => 'fixed',
            'discount_value'    => 450,
            'usage_limit_global' => 1,
            'usage_limit_per_user' => 10,
            'min_cart_amount_minor' => null,
            'eligible_template_ids' => null,
            'starts_at'         => null,
            'ends_at'           => null,
            'is_active'         => 1,
            'created_at'        => '2026-12-21 12:00:00',
            'updated_at'        => '2026-12-21 12:00:00',
        ]));

        // A concurrent confirm's redemption already took the single global
        // slot (committed between this buyer's evaluation and claim).
        $this->redemptions->rows[] = [
            'id'              => 1,
            'coupon_id'       => (int) $this->coupon->id,
            'order_id'        => 899,
            'buyer_id'       => 8,
            'code_snapshot'  => 'LASTSLOT1',
            'discount_minor' => 450,
            'coupon_snapshot' => '{}',
            'created_at'     => '2026-12-21 12:00:00',
        ];

        $this->expectException(CouponExhausted::class);
        $this->expectExceptionMessage('global_exhausted');

        $this->recorder()->record($this->evaluation(), 901, 7);
    }

    public function testTheClaimRefusesWhenThePerUserSlotIsTaken(): void
    {
        // The buyer's own single per-user slot is already spent (a
        // previous order with this coupon).
        $this->redemptions->rows[] = [
            'id'              => 1,
            'coupon_id'       => (int) $this->coupon->id,
            'order_id'        => 899,
            'buyer_id'       => 7,
            'code_snapshot'  => 'LASTSLOT1',
            'discount_minor' => 450,
            'coupon_snapshot' => '{}',
            'created_at'     => '2026-12-21 12:00:00',
        ];

        $this->expectException(CouponExhausted::class);
        $this->expectExceptionMessage('user_exhausted');

        $this->recorder()->record($this->evaluation(), 901, 7);
    }

    public function testAReplayedOrderRecordIsIdempotent(): void
    {
        $this->recorder()->record($this->evaluation(), 901, 7);

        // The confirm replays the SAME order (idempotency key) — the
        // UNIQUE(order_id) anchor + pre-check refuse to double-count.
        $this->recorder()->record($this->evaluation(), 901, 7);

        $this->assertCount(1, $this->redemptions->rows);
    }

    // ----------------------------------------------------------------
    // PM5-REM-02 (PM-AUD-05 PM5-PRO-03d): the claim re-validates the
    // LOCKED row — the coupon can be deactivated or its window closed
    // between the buyer's evaluation and the claim.
    // ----------------------------------------------------------------

    public function testTheClaimRefusesACouponDeactivatedAfterEvaluation(): void
    {
        // The buyer's confirm-time evaluation read an ACTIVE coupon; an
        // admin deactivated it before the claim locked the row.
        $this->coupon = $this->coupons->insert(Coupon::fromRow([
            'id'                => 0,
            'code'              => 'DEADCOUPON',
            'discount_type'     => 'fixed',
            'discount_value'    => 450,
            'usage_limit_global' => 10,
            'usage_limit_per_user' => 10,
            'min_cart_amount_minor' => null,
            'eligible_template_ids' => null,
            'starts_at'         => null,
            'ends_at'           => null,
            'is_active'         => 0,
            'created_at'        => '2026-12-21 12:00:00',
            'updated_at'        => '2026-12-21 12:00:00',
        ]));

        $this->expectException(CouponExhausted::class);
        $this->expectExceptionMessage('inactive');

        $this->recorder()->record($this->evaluation(), 901, 7);
    }

    public function testTheClaimRefusesACouponWhoseWindowClosedAfterEvaluation(): void
    {
        // The coupon's window closed between the evaluation and the claim
        // (the buyer saw a live coupon; the claim locks a row whose window
        // already ended).
        $this->coupon = $this->coupons->insert(Coupon::fromRow([
            'id'                => 0,
            'code'              => 'GONEWINDOW',
            'discount_type'     => 'fixed',
            'discount_value'    => 450,
            'usage_limit_global' => 10,
            'usage_limit_per_user' => 10,
            'min_cart_amount_minor' => null,
            'eligible_template_ids' => null,
            'starts_at'         => '2026-12-20 00:00:00',
            'ends_at'           => '2026-12-20 23:59:59',
            'is_active'         => 1,
            'created_at'        => '2026-12-20 12:00:00',
            'updated_at'        => '2026-12-20 12:00:00',
        ]));

        $this->expectException(CouponExhausted::class);
        $this->expectExceptionMessage('out_of_window');

        $this->recorder()->record($this->evaluation(), 901, 7);
    }

    private function recorder(): RecordCouponRedemption
    {
        // PM5-PRO-03d: the claim carries a Clock — the window re-check on
        // the LOCKED row resolves against a fixed instant ('2026-12-29'),
        // after the GONEWINDOW coupon's '2026-12-20 23:59:59' end.
        return new RecordCouponRedemption(
            $this->redemptions,
            $this->coupons,
            new \Tests\Support\Promotion\FixedClock(),
        );
    }

    private function evaluation(): CouponEvaluation
    {
        return new CouponEvaluation(
            couponId: (int) $this->coupon->id,
            code: 'LASTSLOT1',
            discountMinor: 450,
            snapshot: ['code' => 'LASTSLOT1'],
            discountType: 'fixed',
            discountValue: 450,
        );
    }
}
