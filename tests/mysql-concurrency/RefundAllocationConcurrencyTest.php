<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * MySQL 8.4 cumulative refund allocation concurrency evidence
 * (P1-RF-01, financial P1 follow-up): the finance_refund_allocations
 * anchor SERIALIZES concurrent refund-adjustment events for the same
 * couponed order — executed against the REAL migrated MySQL schema with
 * INDEPENDENT child processes (one CI4 boot + one MySQL connection each)
 * driving the REAL RecordRefundAdjustment command (the subscription
 * target of the finance.refund_processed outbox event), never mocks,
 * never SQLite.
 *
 * Scenarios:
 *
 *   RA1  two DISTINCT concurrent refund events for the same couponed
 *        order (the audit repro numbers: G=1000, D=100, T=900, payables
 *        333/667; refunds 10 + 20): both book, serialization holds, the
 *        FINAL ledger totals are exact — creator reversal 33 (10 + 23),
 *        subsidy reversal 3, net buyer refund 30, one ledger transaction
 *        per refund_ref;
 *
 *   RA2  out-of-order delivery: the larger cumulative event processed
 *        first (20), the smaller delivered late (10) — the late event
 *        books only its cumulative DELTA (never a re-application of its
 *        own amount), the totals converge exactly;
 *
 *   RA3  duplicate redelivery of an already-processed event: no second
 *        ledger transaction, no second movement, no state advance.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers FIN-002 P1-RF-01
 */
final class RefundAllocationConcurrencyTest extends MysqlConcurrencyTestCase
{
    private const CURRENCY = 'USD';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // RA1 — two concurrent distinct refund events: serialized, exact
    // ----------------------------------------------------------------

    public function testTwoConcurrentDistinctRefundEventsSerializeAndReconcileExactly(): void
    {
        [$orderId, $creatorA, $creatorB] = $this->stageCouponedOrder('FM-CONC-RA1-000000000001');

        $a = $this->spawnChild('finance-refund', ['refundRef' => 'RF-CONC-RA1-A', 'orderId' => $orderId, 'amountMinor' => 10, 'currency' => self::CURRENCY]);
        $b = $this->spawnChild('finance-refund', ['refundRef' => 'RF-CONC-RA1-B', 'orderId' => $orderId, 'amountMinor' => 20, 'currency' => self::CURRENCY]);

        $outA = $this->awaitChild($a, 'RA1 refund event A');
        $outB = $this->awaitChild($b, 'RA1 refund event B');

        $this->assertTrue($outA['ok'] === true, 'RA1 event A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'RA1 event B failed: ' . json_encode($outB));
        $this->assertSame(2, (int) $outA['creators'], 'Event A adjusted both creators.');
        $this->assertSame(2, (int) $outB['creators'], 'Event B adjusted both creators.');

        // The serialized anchor state: cumulative 30, subsidy floor(30*100/900)=3,
        // creator reversal 33, version exactly 2 (one per applied event).
        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();

        $this->assertNotNull($anchor, 'The anchor row exists after the race.');
        $this->assertSame(30, (int) $anchor['cumulative_buyer_refund_minor'], 'Both events advanced the cumulative state exactly once each.');
        $this->assertSame(3, (int) $anchor['cumulative_subsidy_reversal_minor']);
        $this->assertSame(33, (int) $anchor['cumulative_creator_reversal_minor']);
        $this->assertSame(2, (int) $anchor['allocation_version'], 'The two events serialized; no double-count.');

        // Per-creator applied state: A floor(33*333/1000)=10, B 23.
        $applied = [];

        foreach (db()->table('finance_refund_allocation_creators')->where('allocation_id', (int) $anchor['id'])->get()->getResultArray() as $row) {
            $applied[(int) $row['creator_id']] = (int) $row['applied_reversal_minor'];
        }

        $this->assertSame([$creatorA => 10, $creatorB => 23], $applied);

        // One ledger transaction PER refund operation; the ledger totals
        // reconcile exactly: creator reversal (33) - subsidy (3) == 30.
        $this->assertSame(2, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->where('kind', 'refund_adjustment')->countAllResults());
        $this->assertSame(33, (int) $this->sum('refund', 'debit', $orderId));
        $this->assertSame(33, (int) $this->sum('refund', 'credit', $orderId));
        $this->assertSame(3, (int) $this->sum('promotion_expense', 'credit', $orderId));
        $this->assertSame(30, (int) $this->sum('refund', 'debit', $orderId) - (int) $this->sum('promotion_expense', 'credit', $orderId));
    }

    // ----------------------------------------------------------------
    // RA2 — out-of-order delivery converges to the cumulative totals
    // ----------------------------------------------------------------

    public function testOutOfOrderDeliveryConvergesToTheCumulativeTotalsExactly(): void
    {
        [$orderId, $creatorA, $creatorB] = $this->stageCouponedOrder('FM-CONC-RA2-000000000001');

        // The LARGER cumulative event processed first; the smaller is
        // delivered LATE (redelivery after a relay restart).
        $first = $this->spawnChild('finance-refund', ['refundRef' => 'RF-CONC-RA2-LARGE', 'orderId' => $orderId, 'amountMinor' => 20, 'currency' => self::CURRENCY]);

        $outFirst = $this->awaitChild($first, 'RA2 large event');
        $this->assertTrue($outFirst['ok'] === true, 'RA2 large event failed: ' . json_encode($outFirst));

        $late = $this->spawnChild('finance-refund', ['refundRef' => 'RF-CONC-RA2-SMALL', 'orderId' => $orderId, 'amountMinor' => 10, 'currency' => self::CURRENCY]);

        $outLate = $this->awaitChild($late, 'RA2 late small event');
        $this->assertTrue($outLate['ok'] === true, 'RA2 late event failed: ' . json_encode($outLate));
        $this->assertSame(2, (int) $outLate['creators'], 'The late event booked its cumulative delta.');

        // Converged totals — IDENTICAL to the in-order partition (RA1).
        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();

        $this->assertSame(30, (int) $anchor['cumulative_buyer_refund_minor']);
        $this->assertSame(33, (int) $anchor['cumulative_creator_reversal_minor']);
        $this->assertSame(2, (int) $anchor['allocation_version']);

        $applied = [];

        foreach (db()->table('finance_refund_allocation_creators')->where('allocation_id', (int) $anchor['id'])->get()->getResultArray() as $row) {
            $applied[(int) $row['creator_id']] = (int) $row['applied_reversal_minor'];
        }

        $this->assertSame([$creatorA => 10, $creatorB => 23], $applied);
        $this->assertSame(2, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->where('kind', 'refund_adjustment')->countAllResults());
        $this->assertSame(30, (int) $this->sum('refund', 'debit', $orderId) - (int) $this->sum('promotion_expense', 'credit', $orderId));
    }

    // ----------------------------------------------------------------
    // RA3 — duplicate redelivery of a processed event is a no-op
    // ----------------------------------------------------------------

    public function testDuplicateRedeliveryOfAProcessedEventIsANoOp(): void
    {
        [$orderId] = $this->stageCouponedOrder('FM-CONC-RA3-000000000001');

        $first = $this->spawnChild('finance-refund', ['refundRef' => 'RF-CONC-RA3-DUP', 'orderId' => $orderId, 'amountMinor' => 10, 'currency' => self::CURRENCY]);

        $outFirst = $this->awaitChild($first, 'RA3 first delivery');
        $this->assertTrue($outFirst['ok'] === true, 'RA3 first delivery failed: ' . json_encode($outFirst));

        $replay = $this->spawnChild('finance-refund', ['refundRef' => 'RF-CONC-RA3-DUP', 'orderId' => $orderId, 'amountMinor' => 10, 'currency' => self::CURRENCY]);

        $outReplay = $this->awaitChild($replay, 'RA3 duplicate redelivery');
        $this->assertTrue($outReplay['ok'] === true, 'RA3 redelivery failed: ' . json_encode($outReplay));
        $this->assertSame(0, (int) $outReplay['creators'], 'The redelivery is an idempotent no-op.');

        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();

        $this->assertSame(10, (int) $anchor['cumulative_buyer_refund_minor'], 'The redelivery advanced nothing.');
        $this->assertSame(1, (int) $anchor['allocation_version']);

        $this->assertSame(1, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->where('kind', 'refund_adjustment')->countAllResults(), 'One refund operation, one ledger transaction.');
        $this->assertSame(10, (int) $this->sum('refund', 'debit', $orderId) - (int) $this->sum('promotion_expense', 'credit', $orderId));
    }

    // ----------------------------------------------------------------
    // Staging (REAL migrated schema rows; no mocks)
    // ----------------------------------------------------------------

    /**
     * The P1 audit repro order: G=1000 (payables 333/667), D=100
     * platform-funded, T=900, fee/tax 0.
     *
     * @return array{int, int, int} orderId, creatorA, creatorB
     */
    private function stageCouponedOrder(string $orderNumber): array
    {
        $creatorA = $this->insertUser();
        $creatorB = $this->insertUser();
        $buyer    = $this->insertUser();

        $orderId = $this->insertCouponedOrder($buyer, $orderNumber, 1000, 100, 900);

        // order_items FK anchors (products + license options) — the shared
        // Order staging helpers are plain portable inserts.
        $familyOne   = \Tests\Support\Order\OrderTestDatabase::family('RA Family One');
        $productOne  = \Tests\Support\Order\OrderTestDatabase::product($creatorA, $familyOne, 'ra-font-one-' . $orderId);
        $licenseOne  = \Tests\Support\Order\OrderTestDatabase::licenseOption($productOne, 1);

        $familyTwo   = \Tests\Support\Order\OrderTestDatabase::family('RA Family Two');
        $productTwo  = \Tests\Support\Order\OrderTestDatabase::product($creatorB, $familyTwo, 'ra-font-two-' . $orderId);
        $licenseTwo  = \Tests\Support\Order\OrderTestDatabase::licenseOption($productTwo, 1);

        $this->insertOrderItem($orderId, $productOne, $licenseOne, $creatorA, 333);
        $this->insertOrderItem($orderId, $productTwo, $licenseTwo, $creatorB, 667);

        return [$orderId, $creatorA, $creatorB];
    }

    private function insertUser(): int
    {
        db()->table('users')->insert([
            'username' => 'conc-' . substr(uniqid('', true), 0, 25),
        ]);

        return (int) db()->insertID();
    }

    private function insertCouponedOrder(int $buyerId, string $orderNumber, int $subtotal, int $discount, int $total): int
    {
        db()->table('orders')->insert([
            'order_number'     => $orderNumber,
            'buyer_id'         => $buyerId,
            'status'           => 'paid',
            'paid_at'          => date('Y-m-d H:i:s'),
            'currency'         => self::CURRENCY,
            'subtotal_minor'   => $subtotal,
            'discount_minor'   => $discount,
            'fee_minor'        => 0,
            'tax_minor'        => 0,
            'total_minor'      => $total,
            'coupon_snapshot'  => json_encode(['coupon_id' => 9, 'code' => 'P1RF01', 'funding_source' => 'platform']),
            'idempotency_key'  => 'conc-' . uniqid('', true),
            'created_at'       => date('Y-m-d H:i:s'),
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);

        return (int) db()->insertID();
    }

    private function insertOrderItem(int $orderId, int $productId, int $licenseOptionId, int $creatorId, int $totalMinor): void
    {
        db()->table('order_items')->insert([
            'order_id'             => $orderId,
            'product_id'           => $productId,
            'product_slug'         => 'conc-font-' . $creatorId,
            'product_display_name' => 'Concurrency Font',
            'creator_id'           => $creatorId,
            'creator_display_name' => 'Creator ' . $creatorId,
            'license_option_id'    => $licenseOptionId,
            'license_snapshot'     => '{}',
            'unit_price_minor'     => $totalMinor,
            'total_minor'          => $totalMinor,
            'fee_minor'            => 0,
            'quantity'             => 1,
            'created_at'           => date('Y-m-d H:i:s'),
        ]);
    }

    private function sum(string $category, string $direction, int $orderId): int
    {
        $db = db();
        $row = $db->query(
            'SELECT COALESCE(SUM(entry.amount_minor), 0) AS total'
            . ' FROM ' . $db->DBPrefix . 'ledger_entries entry'
            . ' INNER JOIN ' . $db->DBPrefix . 'ledger_transactions txn ON txn.id = entry.ledger_transaction_id'
            . ' WHERE txn.order_id = ? AND entry.category = ? AND entry.direction = ?',
            [$orderId, $category, $direction],
        )->getRowArray();

        return (int) ($row['total'] ?? 0);
    }
}
