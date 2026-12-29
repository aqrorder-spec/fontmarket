<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Common\Tx\AtomicTransaction;
use Modules\Promotion\Application\DTO\CouponEvaluation;
use Modules\Promotion\Config\Services as PromotionServices;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM5-REM-01 (PM-AUD-05 finding PM5-PRO-01, 2026-12-29): the coupon claim on
 * the REAL driver. `DatabaseCouponRepository::lockForUpdate` takes a
 * `SELECT … FOR UPDATE` on the coupon row only on MySQLi — the branch the
 * SQLite test lane never reaches — and the usage limits are COUNT queries over
 * the ledger (no `used_count` column), so the lock is the only thing standing
 * between two concurrent confirms and an over-redeemed coupon.
 *
 * Lane (a) executes the REAL `RecordCouponRedemption` on MySQL 8.4: the
 * production branch must run and land its ledger row. Lane (b) races two
 * child processes for the LAST slot of a `usage_limit_global = 1` coupon:
 * exactly one ledger row, the loser typed `CouponExhausted`.
 *
 * @covers PM5-PRO-01
 */
final class CouponClaimMySqlTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();

        // The production recorder is resolved through the module registrar
        // chain, which fires at pre_system in the web entry only.
        \Config\Services::registerModules();
    }

    public function testTheClaimExecutesOnTheMysqlDriverAndLandsItsLedgerRow(): void
    {
        $this->assertDriverIsMysql();

        [$couponId, $orderIds, $buyerId] = $this->stage(orders: 1);

        $this->claim($couponId, $orderIds[0], $buyerId);

        self::assertSame(1, $this->countRows('coupon_redemptions', ['coupon_id' => $couponId]));
        self::assertSame(1, $this->countRows('coupon_redemptions', ['order_id' => $orderIds[0]]));
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-PRO-03d) on the REAL driver: the coupon is
     * deactivated between the buyer's evaluation and the claim — the claim
     * re-validates the LOCKED row and refuses typed (CouponExhausted
     * 'inactive'), no ledger row. Before the fix the claim only re-checked
     * null + the two usage limits, so a deactivated coupon's slot was
     * still spent.
     */
    public function testACouponDeactivatedBetweenEvaluationAndClaimIsRefusedOnTheLockedRow(): void
    {
        $this->assertDriverIsMysql();

        [$couponId, $orderIds, $buyerId] = $this->stage(orders: 1);

        // The deactivation lands between evaluation and claim (the state
        // the locked row must re-validate).
        db()->table('coupons')->where('id', $couponId)->update(['is_active' => 0, 'updated_at' => date('Y-m-d H:i:s')]);

        try {
            $this->claim($couponId, $orderIds[0], $buyerId);
            self::fail('The claim must refuse a coupon deactivated before the claim.');
        } catch (\Modules\Promotion\Domain\Exceptions\CouponExhausted $refused) {
            self::assertStringContainsString('inactive', $refused->getMessage());
        }

        self::assertSame(0, $this->countRows('coupon_redemptions', ['coupon_id' => $couponId]), 'no ledger row lands for the refused claim.');
    }

    public function testTwoRacingClaimsForTheLastSlotLandOneRowAndTheLoserIsTyped(): void
    {
        $this->assertDriverIsMysql();

        [$couponId, $orderIds, $buyerId] = $this->stage(orders: 2);

        $first  = $this->spawnChild('coupon-claim', [
            'couponId' => $couponId, 'orderId' => $orderIds[0], 'buyerId' => $buyerId, 'code' => 'PM5-LAST-SLOT',
        ]);
        $second = $this->spawnChild('coupon-claim', [
            'couponId' => $couponId, 'orderId' => $orderIds[1], 'buyerId' => $buyerId, 'code' => 'PM5-LAST-SLOT',
        ]);

        $outcomes = [$this->awaitChild($first, 'claim A'), $this->awaitChild($second, 'claim B')];

        self::assertSame(
            1,
            count(array_filter($outcomes, static fn (array $outcome): bool => ($outcome['recorded'] ?? false) === true)),
            'Exactly one claimant records the last slot: ' . json_encode($outcomes, JSON_UNESCAPED_SLASHES),
        );
        self::assertSame(
            1,
            count(array_filter($outcomes, static fn (array $outcome): bool => ($outcome['raced'] ?? false) === true)),
            'The other claimant is refused typed: ' . json_encode($outcomes, JSON_UNESCAPED_SLASHES),
        );
        self::assertSame(1, $this->countRows('coupon_redemptions', ['coupon_id' => $couponId]));
    }

    private function claim(int $couponId, int $orderId, int $buyerId): void
    {
        // The production boundary: the claim runs inside a transaction
        // (ConfirmCheckout holds one around it).
        AtomicTransaction::run(
            'coupon_claim#' . $orderId,
            static fn () => PromotionServices::couponRedemptionRecorder()
                ->record(self::evaluation($couponId), $orderId, $buyerId),
        );
    }

    private static function evaluation(int $couponId): CouponEvaluation
    {
        return new CouponEvaluation($couponId, 'PM5-LAST-SLOT', 450, ['coupon_id' => $couponId], 'percentage', 10);
    }

    /**
     * @return array{int, list<int>, int} coupon id, order ids, buyer id
     */
    private function stage(int $orders): array
    {
        $suffix = substr(uniqid('', true), 0, 10);

        db()->table('users')->insert(['username' => 'pm5c-' . $suffix]);
        $buyerId = (int) db()->insertID();

        db()->table('coupons')->insert([
            'code'                => 'PM5-' . strtoupper($suffix),
            'discount_type'       => 'percentage',
            'discount_value'      => 10,
            'usage_limit_global'  => 1,
            'is_active'           => 1,
        ]);
        $couponId = (int) db()->insertID();

        $orderIds = [];

        for ($i = 1; $i <= $orders; $i++) {
            db()->table('orders')->insert([
                'order_number'   => 'PM5-' . strtoupper($suffix) . '-' . $i,
                'buyer_id'       => $buyerId,
                'status'         => 'pending_payment',
                'currency'       => 'USD',
                'subtotal_minor' => 4500,
                'discount_minor' => 450,
                'total_minor'    => 4050,
                'idempotency_key' => 'pm5-' . $suffix . '-' . $i,
                'created_at'     => date('Y-m-d H:i:s'),
                'updated_at'     => date('Y-m-d H:i:s'),
            ]);

            $orderIds[] = (int) db()->insertID();
        }

        return [$couponId, $orderIds, $buyerId];
    }
}
