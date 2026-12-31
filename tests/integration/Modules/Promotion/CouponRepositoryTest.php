<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Promotion;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Promotion\Domain\Entities\Coupon;
use Modules\Promotion\Domain\Entities\CouponRedemption;
use Modules\Promotion\Domain\Enums\DiscountType;
use Modules\Promotion\Domain\Exceptions\InvalidCoupon;
use Modules\Promotion\Infrastructure\Models\CouponModel;
use Modules\Promotion\Infrastructure\Models\CouponRedemptionModel;
use Modules\Promotion\Infrastructure\Repositories\DatabaseCouponRedemptionRepository;
use Modules\Promotion\Infrastructure\Repositories\DatabaseCouponRepository;
use Tests\Support\Checkout\CheckoutTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * Coupon + redemption repositories over the real SQLite schema (PRD
 * §6.10): insert/read round-trips (incl. the eligible-template JSON),
 * the case-normalized code lookups with the inactive-indistinguishable
 * contract, the admin update paths, the usage-count reads the
 * evaluation lane feeds on, and the UNIQUE(order_id) idempotence
 * constraint the recorder relies on.
 *
 * @covers MKT-001 MKT-002 MKT-004
 */
final class CouponRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabaseCouponRepository $coupons;

    private DatabaseCouponRedemptionRepository $redemptions;

    protected function setUp(): void
    {
        parent::setUp();

        // Buyers + orders parents for the redemption FKs (coupons FKs are
        // satisfied by the coupon inserts below).
        CheckoutTestDatabase::stageAll([11, 22, 33]);

        db()->table('coupon_redemptions')->truncate();
        db()->table('coupons')->truncate();

        $this->redemptions = new DatabaseCouponRedemptionRepository(new CouponRedemptionModel());
        $this->coupons     = new DatabaseCouponRepository(new CouponModel(), new CouponRedemptionModel());
    }

    protected function tearDown(): void
    {
        // FK-safe master cleanup (the staged orders/checkout rows and the
        // coupon tables themselves; users rows persist idempotently).
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testInsertRoundTripsEveryRuleField(): void
    {
        // The activation window must straddle the test's own clock — a
        // hard-coded window is a time bomb (isActive below detonates the
        // moment the seeded ends_at slips into the past; the same class
        // detonated CheckoutCouponFlowTest on 2026-12-31 12:00 UTC).
        $startsAt = date('Y-m-d H:i:s', time() - 86400);
        $endsAt   = date('Y-m-d H:i:s', time() + 30 * 86400);

        $stored = $this->insertCoupon([
            'code'          => 'ROUNDTRIP',
            'discount_type' => 'fixed',
            'discount_value' => 1500,
        ], [
            'usage_limit_global'    => 100,
            'usage_limit_per_user'  => 2,
            'min_cart_amount_minor' => 5000,
            'eligible_template_ids' => [301, 302],
            'starts_at'             => $startsAt,
            'ends_at'               => $endsAt,
        ]);

        self::assertGreaterThan(0, (int) $stored->id);
        self::assertSame('ROUNDTRIP', $stored->code);
        self::assertSame(DiscountType::FIXED, $stored->discountType);
        self::assertSame(1500, $stored->discountValue);
        self::assertSame(100, $stored->usageLimitGlobal);
        self::assertSame(2, $stored->usageLimitPerUser);
        self::assertSame(5000, $stored->minCartAmountMinor);
        self::assertSame([301, 302], $stored->eligibleTemplateIds);
        self::assertSame($startsAt, $stored->startsAt);
        self::assertSame($endsAt, $stored->endsAt);
        self::assertTrue($stored->isActive);
    }

    public function testCodeLookupIsCaseInsensitive(): void
    {
        $this->insertCoupon(['code' => 'CASECODE']);

        self::assertNotNull($this->coupons->findByCode('casecode'));
        self::assertNotNull($this->coupons->findByCode('CaseCode'));
        self::assertNull($this->coupons->findByCode('OTHER'));
    }

    public function testActiveLookupHidesInactiveCoupons(): void
    {
        $stored = $this->insertCoupon(['code' => 'HIDDEN']);
        $this->coupons->updateActive((int) $stored->id, false);

        // The inactive code is indistinguishable from an unknown one —
        // no coupon enumeration leak through the evaluation seam.
        self::assertNull($this->coupons->findActiveByCode('HIDDEN'));
        self::assertNotNull($this->coupons->findByCode('HIDDEN'));

        $this->coupons->updateActive((int) $stored->id, true);
        self::assertNotNull($this->coupons->findActiveByCode('HIDDEN'));
    }

    public function testUpdateRulesRewritesOnlyTheRuleColumns(): void
    {
        $stored = $this->insertCoupon(['code' => 'EDITME', 'discount_value' => 5]);

        $this->coupons->updateRules(Coupon::draft(
            'EDITME',
            DiscountType::PERCENTAGE,
            25,
            10,
            null,
            null,
            null,
            null,
            null,
        )->withId((int) $stored->id));

        $fresh = $this->coupons->find((int) $stored->id);

        self::assertNotNull($fresh);
        self::assertSame(25, $fresh->discountValue);
        self::assertSame(10, $fresh->usageLimitGlobal);
        self::assertNull($fresh->usageLimitPerUser);
        self::assertTrue($fresh->isActive, 'updateRules must never touch the activation switch');
    }

    public function testUsageCountsReadTheRedemptionLedger(): void
    {
        $couponA = $this->insertCoupon(['code' => 'COUNTA']);
        $couponB = $this->insertCoupon(['code' => 'COUNTB']);

        $this->redeem((int) $couponA->id, 501, 11);
        $this->redeem((int) $couponA->id, 502, 22);
        $this->redeem((int) $couponA->id, 503, 22);
        $this->redeem((int) $couponB->id, 504, 11);

        self::assertSame(3, $this->coupons->countGlobalRedemptions((int) $couponA->id));
        self::assertSame(1, $this->coupons->countGlobalRedemptions((int) $couponB->id));
        self::assertSame(2, $this->coupons->countUserRedemptions((int) $couponA->id, 22));
        self::assertSame(1, $this->coupons->countUserRedemptions((int) $couponA->id, 11));
    }

    public function testBatchedCountsAreGroupedAndZeroFilled(): void
    {
        $couponA = $this->insertCoupon(['code' => 'BATCHA']);
        $couponB = $this->insertCoupon(['code' => 'BATCHB']);
        $couponC = $this->insertCoupon(['code' => 'BATCHC']);

        $this->redeem((int) $couponA->id, 601, 11);
        $this->redeem((int) $couponA->id, 602, 11);
        $this->redeem((int) $couponB->id, 603, 11);

        $counts = $this->redemptions->countsByCouponIds([
            (int) $couponA->id,
            (int) $couponB->id,
            (int) $couponC->id,
        ]);

        self::assertSame(2, $counts[(int) $couponA->id]);
        self::assertSame(1, $counts[(int) $couponB->id]);
        self::assertSame(0, $counts[(int) $couponC->id]);
    }

    public function testRedemptionExistsForOrderIsTheIdempotenceProbe(): void
    {
        $coupon = $this->insertCoupon(['code' => 'IDEM']);

        self::assertFalse($this->redemptions->existsForOrder(701));

        $this->redeem((int) $coupon->id, 701, 11);

        self::assertTrue($this->redemptions->existsForOrder(701));
        self::assertFalse($this->redemptions->existsForOrder(702));
    }

    public function testOneRedemptionPerOrderIsSchemaEnforced(): void
    {
        $coupon = $this->insertCoupon(['code' => 'UNIQ']);

        $this->redeem((int) $coupon->id, 801, 11);

        $this->expectException(\CodeIgniter\Database\Exceptions\DatabaseException::class);

        $this->redeem((int) $coupon->id, 801, 11);
    }

    public function testLedgerListsNewestFirst(): void
    {
        $coupon = $this->insertCoupon(['code' => 'LEDGER']);

        $this->redeem((int) $coupon->id, 901, 11);
        $this->redeem((int) $coupon->id, 902, 11);
        $this->redeem((int) $coupon->id, 903, 11);

        $rows = $this->redemptions->listForCoupon((int) $coupon->id, 1, 10);

        self::assertSame([903, 902, 901], array_map(
            static fn (CouponRedemption $row): int => $row->orderId,
            $rows,
        ));

        self::assertSame(3, $this->redemptions->countForCoupon((int) $coupon->id));
    }

    // ----------------------------------------------------------------

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $optional
     */
    private function insertCoupon(array $fields, array $optional = []): Coupon
    {
        $coupon = Coupon::draft(
            (string) $fields['code'],
            DiscountType::from((string) ($fields['discount_type'] ?? 'percentage')),
            (int) ($fields['discount_value'] ?? 10),
            $optional['usage_limit_global'] ?? null,
            $optional['usage_limit_per_user'] ?? null,
            $optional['min_cart_amount_minor'] ?? null,
            $optional['eligible_template_ids'] ?? null,
            $optional['starts_at'] ?? null,
            $optional['ends_at'] ?? null,
        );

        return $this->coupons->insert($coupon);
    }

    private function redeem(int $couponId, int $orderId, int $buyerId): void
    {
        $this->ensureOrderRow($orderId, $buyerId);

        $this->redemptions->insert(CouponRedemption::record(
            $couponId,
            $orderId,
            $buyerId,
            'SEED',
            450,
            '{}',
        ));
    }

    /**
     * Minimal orders parent row so the redemption FKs stay satisfied (the
     * money values here are staging only — the coupon lane never reads
     * them).
     */
    private function ensureOrderRow(int $orderId, int $buyerId): void
    {
        $existing = db()->table('orders')->where('id', $orderId)->get()->getRowArray();

        if ($existing !== null) {
            return;
        }

        db()->table('orders')->insert([
            'id'              => $orderId,
            'order_number'    => sprintf('FM-Stage%08d', $orderId),
            'buyer_id'        => $buyerId,
            'status'          => 'pending_payment',
            'currency'        => 'USD',
            'subtotal_minor'  => 4500,
            'discount_minor'  => 450,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'     => 4050,
            'idempotency_key' => sprintf('stage-key-%d', $orderId),
            'placed_at'       => '2026-12-21 12:00:00',
            'created_at'      => '2026-12-21 12:00:00',
            'updated_at'      => '2026-12-21 12:00:00',
        ]);
    }
}
