<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Order;

use Tests\Support\Explain\ExplainPlanAssertions;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\TestCase;

/**
 * Phase-6 EXPLAIN evidence lane — session-9 completion: the order-list
 * half of the residual owner-run EXPLAIN field ("order list + dashboard
 * aggregates remain owner-run — EXPLAIN at the owner gate", CHECKPOINTS)
 * becomes SUITE-PRODUCED, mirroring the session-6 catalog lane.
 *
 * Statements covered (each mirrors DatabaseOrderRepository /
 * DatabaseOrderItemRepository shapes exactly — bound parameters inlined
 * as literals, EXPLAIN only):
 *
 *   1. buyer listing rows (buyer_id filter, placed_at/id DESC, LIMIT);
 *   2. buyer listing count (countAllResults WHERE buyer_id);
 *   3. item-counts batch (order_id IN + GROUP BY — the no-N+1 seam);
 *   4. admin monitor listing (status filter — the (status, paid_at)
 *      index).
 *
 * Scoped OUT, deliberately (probe-verified, documented for the owner):
 * the admin q-filter `order_number LIKE 'FM-…%'` prefix scan — MySQL
 * range-scans the UNIQUE order_number index but SQLite's case-insensitive
 * LIKE cannot convert the prefix to a range, so it bare-scans; bounded
 * admin-monitor surface on a paginated, bounded-volume table, not a hot
 * read path.
 *
 * Seeding is deliberately SKEWED (matching predicates are the minority)
 * so cost planners keep index access attractive.
 *
 * @covers PAY-001 CHK-003
 */
final class OrderListExplainPlanTest extends TestCase
{
    private const BUYER = 7;

    private const LIST_PROJECTION = 'orders.id, orders.order_number, orders.buyer_id, orders.status, '
        . 'orders.currency, orders.total_minor, orders.placed_at';

    /** @var list<int> buyer-owned order ids (the item-count seam input) */
    private array $buyerOrderIds = [];

    protected function setUp(): void
    {
        parent::setUp();

        OrderTestDatabase::stageAll([self::BUYER, 8, 9, 10]);

        $familyId  = OrderTestDatabase::family('Explain Lane Family');
        $productId = OrderTestDatabase::product(8, $familyId, 'explain-lane-product');
        $optionId  = OrderTestDatabase::licenseOption($productId);

        // Buyer 7: 3 orders (one paid — the status lane), buyers 8/9/10:
        // 4 each, all pending — buyer_id and status predicates stay
        // selective (3/15 and 2/15).
        $this->buyerOrderIds = [
            OrderTestDatabase::order(self::BUYER, 'FM-EXPLAIN-0001', ['placed_at' => '2026-12-01 10:00:00']),
            OrderTestDatabase::order(self::BUYER, 'FM-EXPLAIN-0002', ['placed_at' => '2026-12-02 10:00:00']),
            OrderTestDatabase::order(self::BUYER, 'FM-EXPLAIN-0003', ['placed_at' => '2026-12-03 10:00:00', 'status' => 'paid']),
        ];

        foreach ([8, 9, 10] as $other) {
            for ($i = 1; $i <= 4; $i++) {
                OrderTestDatabase::order($other, sprintf('FM-EXPLAIN-O%d%d', $other, $i), [
                    'placed_at' => sprintf('2026-12-%02d 10:00:00', $i),
                ]);
            }
        }

        // One paid order outside the buyer set keeps the status predicate
        // selective without widening the buyer's own footprint.
        OrderTestDatabase::order(9, 'FM-EXPLAIN-0004', ['placed_at' => '2026-12-04 10:00:00', 'status' => 'paid']);

        // Items on the buyer's orders — the countsForOrderIds seam.
        foreach ($this->buyerOrderIds as $orderId) {
            OrderTestDatabase::item($orderId, $productId, 8, $optionId);
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testBuyerListingRowsUsesIndexes(): void
    {
        $sql = db()->table('orders')
            ->select(self::LIST_PROJECTION)
            ->where('buyer_id', self::BUYER)
            ->orderBy('placed_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(20, 0)
            ->getCompiledSelect();

        ExplainPlanAssertions::assertPlansUseIndexes('buyer order listing rows', $sql);
    }

    public function testBuyerListingCountUsesIndexes(): void
    {
        $sql = 'SELECT COUNT(*) FROM ' . db()->prefixTable('orders')
            . ' WHERE buyer_id = ' . self::BUYER;

        ExplainPlanAssertions::assertPlansUseIndexes('buyer order listing count', $sql);
    }

    public function testItemCountsBatchUsesIndexes(): void
    {
        $ids = implode(', ', $this->buyerOrderIds);

        $sql = db()->table('order_items')
            ->select('order_id, COUNT(*) AS item_count')
            ->whereIn('order_id', $this->buyerOrderIds)
            ->groupBy('order_id')
            ->getCompiledSelect();

        ExplainPlanAssertions::assertPlansUseIndexes('order item counts batch (' . $ids . ')', $sql);
    }

    public function testAdminMonitorListingStatusFilterUsesIndexes(): void
    {
        $sql = db()->table('orders')
            ->select(self::LIST_PROJECTION)
            ->where('status', 'paid')
            ->orderBy('placed_at', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(20, 0)
            ->getCompiledSelect();

        ExplainPlanAssertions::assertPlansUseIndexes('admin monitor listing (status filter)', $sql);
    }
}
