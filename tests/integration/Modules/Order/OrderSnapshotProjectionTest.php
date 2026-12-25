<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Order;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Order\Application\Queries\OrderSnapshotQuery;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderItemRepository;
use Modules\Order\Infrastructure\Repositories\DatabaseOrderRepository;
use Modules\Order\Infrastructure\Models\OrderItemModel;
use Modules\Order\Infrastructure\Models\OrderModel;
use Tests\Support\Order\FixedClock;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\TestCase;

/**
 * FIN-CP02/F01 remediation coverage (plan docs/plans/2026-12-25-fin-cp02-f01-coupon-snapshot-projection-remediation.md):
 * the production OrderSnapshotQuery seam MUST project the stored
 * orders.coupon_snapshot as a DECODED array — the F-03 funding guards
 * (RecordOrderSettlement / RecordRefundAdjustment) read
 * order['coupon_snapshot'] with an is_array() gate, and the pre-F01
 * projection omitted the field entirely, starving the guards on the real
 * seam (every couponed order settled under the legacy platform policy
 * regardless of the stored funding_source).
 *
 * Runs on the SQLite lane locally and MySQL 8.4 in CI — the REAL
 * repositories over the REAL migrated schema; no fakes on this seam.
 *
 * @covers FIN-001 FIN-003 FIN-INV-06
 */
final class OrderSnapshotProjectionTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER_A = 7;
    private const BUYER_B = 9;

    private OrderSnapshotQuery $query;

    protected function setUp(): void
    {
        parent::setUp();

        OrderTestDatabase::stageAll([self::BUYER_A, self::BUYER_B]);

        $this->query = new OrderSnapshotQuery(
            new DatabaseOrderRepository(new OrderModel(), new \Modules\Order\Infrastructure\Models\OrderItemModel(), new FixedClock()),
            new DatabaseOrderItemRepository(new OrderItemModel(), new FixedClock()),
        );
    }

    protected function tearDown(): void
    {
        OrderTestDatabase::regressAll();

        parent::tearDown();
    }

    /**
     * The core F01 contract: a couponed order's stored JSON snapshot is
     * projected DECODED — funding_source visible to the guards.
     */
    public function testCouponedOrderProjectsDecodedCouponSnapshotById(): void
    {
        $orderId = OrderTestDatabase::order(self::BUYER_A, 'FM-SnapProj0000000001', [
            'status'         => 'paid',
            'subtotal_minor' => 4500,
            'discount_minor' => 450,
            'total_minor'    => 4050,
            'coupon_snapshot' => '{"coupon_id":5,"code":"SAVE10","funding_source":"platform"}',
            'paid_at'        => '2026-12-18 12:05:00',
        ]);

        $snapshot = $this->query->orderWithItems($orderId);

        self::assertNotNull($snapshot);
        self::assertIsArray($snapshot->order['coupon_snapshot'], 'F01: the projection must carry the decoded coupon snapshot.');
        self::assertSame('platform', $snapshot->order['coupon_snapshot']['funding_source']);
        self::assertSame('SAVE10', $snapshot->order['coupon_snapshot']['code']);
    }

    /**
     * Same contract over the by-number lookup (the refund lanes resolve
     * snapshots by public order number).
     */
    public function testCouponedOrderProjectsDecodedCouponSnapshotByNumber(): void
    {
        OrderTestDatabase::order(self::BUYER_A, 'FM-SnapProj0000000002', [
            'status'         => 'paid',
            'subtotal_minor' => 1000,
            'discount_minor' => 100,
            'total_minor'    => 900,
            'coupon_snapshot' => '{"coupon_id":9,"code":"REC02","funding_source":"merchant"}',
            'paid_at'        => '2026-12-18 12:05:00',
        ]);

        $snapshot = $this->query->orderWithItemsByNumber('FM-SnapProj0000000002');

        self::assertNotNull($snapshot);
        self::assertIsArray($snapshot->order['coupon_snapshot']);
        self::assertSame('merchant', $snapshot->order['coupon_snapshot']['funding_source']);
    }

    /**
     * Non-couponed orders (NULL column) degrade to an empty array — the
     * read path never parse-fails and the guards' legacy branch is
     * unaffected (funding_source absent → documented platform posture).
     */
    public function testNonCouponedOrderProjectsEmptyCouponSnapshot(): void
    {
        $orderId = OrderTestDatabase::order(self::BUYER_A, 'FM-SnapProj0000000003', [
            'status'         => 'paid',
            'subtotal_minor' => 1000,
            'total_minor'    => 1000,
            'paid_at'        => '2026-12-18 12:05:00',
        ]);

        $snapshot = $this->query->orderWithItems($orderId);

        self::assertNotNull($snapshot);
        self::assertSame([], $snapshot->order['coupon_snapshot']);
    }

    /**
     * Malformed stored JSON degrades to [] (license_snapshot decode
     * pattern: the read path never throws) — recorded posture in the plan;
     * the writer is json_encode(JSON_THROW_ON_ERROR), so production rows
     * are valid JSON or NULL.
     */
    public function testMalformedCouponSnapshotDegradesToEmptyArray(): void
    {
        $orderId = OrderTestDatabase::order(self::BUYER_A, 'FM-SnapProj0000000004', [
            'status'         => 'paid',
            'subtotal_minor' => 4500,
            'discount_minor' => 450,
            'total_minor'    => 4050,
            'coupon_snapshot' => '{"coupon_id":5,',
            'paid_at'        => '2026-12-18 12:05:00',
        ]);

        $snapshot = $this->query->orderWithItems($orderId);

        self::assertNotNull($snapshot);
        self::assertSame([], $snapshot->order['coupon_snapshot']);
    }
}
