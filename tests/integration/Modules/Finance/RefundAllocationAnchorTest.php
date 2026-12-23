<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Common\Contracts\AuditWriterInterface;
use Modules\Finance\Application\Commands\RecordRefundAdjustment;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\OrderSnapshotProvider;
use Tests\Support\Finance\FixedClock;
use Tests\Support\Finance\SpyAuditWriter;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\TestCase;

/**
 * P1-RF-01 cumulative refund allocation integration lane (SQLite 'tests'
 * group, REAL Finance migrations + REAL Order module snapshot): the
 * finance_refund_allocations anchor lifecycle, the serialized boundary
 * (allocation advance + ledger append + audit commit together — a ledger
 * failure rolls the allocation state back), out-of-order/duplicate event
 * delivery convergence, and the fail-closed held outcomes — on the REAL
 * migrated schema, never stand-ins for the Finance tables.
 *
 * @group Database
 *
 * @covers FIN-002 P1-RF-01
 */
final class RefundAllocationAnchorTest extends TestCase
{
    private const BUYER_ID   = 901;
    private const CREATOR_A  = 902;
    private const CREATOR_B  = 903;

    private static bool $modulesRegistered = false;

    private SpyAuditWriter $audit;

    private RecordRefundAdjustment $command;

    protected function setUp(): void
    {
        parent::setUp();

        // The Order module's snapshot seam registers through the central
        // module registrar (same call the feature lanes and the MySQL
        // concurrency children use); once per process.
        if (! self::$modulesRegistered) {
            \Config\Services::registerModules();
            self::$modulesRegistered = true;
        }

        DatabaseProvider::migrate();
        OrderTestDatabase::stageAll([self::BUYER_ID, self::CREATOR_A, self::CREATOR_B]);

        $this->audit   = new SpyAuditWriter();
        $this->command = new RecordRefundAdjustment(
            (new OrderSnapshotProvider())->orderSnapshotQuery(),
            DatabaseProvider::ledgerAccountRepository(),
            DatabaseProvider::ledgerTransactionRepository(),
            DatabaseProvider::refundAllocationRepository(),
            $this->audit,
            new FixedClock(),
        );
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The anchor lifecycle + the exact minor-unit reconciliation
    // ----------------------------------------------------------------

    public function testFirstRefundCreatesTheAnchorAndBooksExactDeltas(): void
    {
        $orderId = $this->stageCouponedOrder('FM-P1Rf01Int00000001', [
            [self::CREATOR_A, 333],
            [self::CREATOR_B, 667],
        ]);

        self::assertSame(2, $this->command->handle('RF-P1Rf01Int00000001', $orderId, 10, 'USD'));

        // The anchor row: snapshotted T/D + the advanced cumulative state.
        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();

        self::assertNotNull($anchor, 'The first refund event creates the order-level allocation anchor.');
        self::assertSame(900, (int) $anchor['captured_total_minor']);
        self::assertSame(100, (int) $anchor['discount_minor']);
        self::assertSame(10, (int) $anchor['cumulative_buyer_refund_minor']);
        self::assertSame(1, (int) $anchor['cumulative_subsidy_reversal_minor']);
        self::assertSame(11, (int) $anchor['cumulative_creator_reversal_minor']);
        self::assertSame(1, (int) $anchor['allocation_version']);

        // The per-creator applied state: {A: 3, B: 8}.
        $applied = [];

        foreach (db()->table('finance_refund_allocation_creators')->where('allocation_id', (int) $anchor['id'])->get()->getResultArray() as $row) {
            $applied[(int) $row['creator_id']] = (int) $row['applied_reversal_minor'];
        }

        self::assertSame([self::CREATOR_A => 3, self::CREATOR_B => 8], $applied);

        // The ledger movement: creator refund debits 3 + 8, platform
        // mirrored credits 11, promotion_expense credit 1 — one ledger
        // transaction per refund_ref with the source_key anchor.
        $txn = db()->table('ledger_transactions')
            ->where('refund_ref', 'RF-P1Rf01Int00000001')
            ->get()
            ->getRowArray();

        self::assertNotNull($txn);
        self::assertSame('refund_adjustment:' . 'RF-P1Rf01Int00000001', $txn['source_key']);

        self::assertSame(3 + 8, (int) $this->categorySum('refund', 'debit', (int) $txn['id']));
        self::assertSame(3 + 8, (int) $this->categorySum('refund', 'credit', (int) $txn['id']));
        self::assertSame(1, (int) $this->categorySum('promotion_expense', 'credit', (int) $txn['id']));

        // THE invariant: 11 - 1 == 10 == the buyer cash returned.
        self::assertSame(
            10,
            (int) $this->categorySum('refund', 'debit', (int) $txn['id']) - (int) $this->categorySum('promotion_expense', 'credit', (int) $txn['id']),
        );
    }

    public function testOutOfOrderAndDuplicateDeliveryConvergesToTheCumulativeTotals(): void
    {
        $orderId = $this->stageCouponedOrder('FM-P1Rf01Int00000002', [
            [self::CREATOR_A, 333],
            [self::CREATOR_B, 667],
        ]);

        // OUT-OF-ORDER: the LARGER event first (20), the smaller (10) late.
        $this->command->handle('RF-P1Rf01Int0002Late', $orderId, 20, 'USD');
        $this->command->handle('RF-P1Rf01Int0002Early', $orderId, 10, 'USD');

        // DUPLICATE redelivery of the first event: no re-application.
        self::assertSame(0, $this->command->handle('RF-P1Rf01Int0002Late', $orderId, 20, 'USD'));

        // The cumulative state converged: R_c = 30, subsidy floor(30*100/900)=3,
        // creator target 33 -> A floor(33*333/1000)=10, B 23.
        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();

        self::assertSame(30, (int) $anchor['cumulative_buyer_refund_minor']);
        self::assertSame(3, (int) $anchor['cumulative_subsidy_reversal_minor']);
        self::assertSame(33, (int) $anchor['cumulative_creator_reversal_minor']);
        self::assertSame(2, (int) $anchor['allocation_version'], 'Only the two distinct refund operations advanced the version.');

        $applied = [];

        foreach (db()->table('finance_refund_allocation_creators')->where('allocation_id', (int) $anchor['id'])->get()->getResultArray() as $row) {
            $applied[(int) $row['creator_id']] = (int) $row['applied_reversal_minor'];
        }

        self::assertSame([self::CREATOR_A => 10, self::CREATOR_B => 23], $applied);

        // One ledger transaction per DISTINCT refund operation — the
        // duplicate redelivery appended nothing.
        self::assertSame(2, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->where('kind', 'refund_adjustment')->countAllResults());
        self::assertSame(30, (int) $this->orderCategorySum($orderId, 'refund', 'debit') - (int) $this->orderCategorySum($orderId, 'promotion_expense', 'credit'));
    }

    public function testALedgerFailureRollsBackTheAllocationStateAdvance(): void
    {
        $orderId = $this->stageCouponedOrder('FM-P1Rf01Int00000003', [
            [self::CREATOR_A, 333],
            [self::CREATOR_B, 667],
        ]);

        $command = new RecordRefundAdjustment(
            (new OrderSnapshotProvider())->orderSnapshotQuery(),
            DatabaseProvider::ledgerAccountRepository(),
            DatabaseProvider::ledgerTransactionRepository(),
            DatabaseProvider::refundAllocationRepository(),
            new class () implements AuditWriterInterface {
                public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
                {
                    throw new \RuntimeException('audit lane failure (test double)');
                }
            },
            new FixedClock(),
        );

        try {
            $command->handle('RF-P1Rf01Int00000003', $orderId, 10, 'USD');
            self::fail('The audit failure must propagate out of the boundary.');
        } catch (\RuntimeException $expected) {
            // The boundary rolled back: no anchor advance, no ledger rows.
        }

        self::assertSame(0, (int) db()->table('finance_refund_allocations')->where('order_id', $orderId)->countAllResults(), 'The cold anchor insert rolled back with the boundary.');
        self::assertSame(0, (int) db()->table('ledger_transactions')->where('refund_ref', 'RF-P1Rf01Int00000003')->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_entries')->countAllResults());
    }

    public function testAnchorDriftHoldsTheAdjustmentFailClosed(): void
    {
        $orderId = $this->stageCouponedOrder('FM-P1Rf01Int00000004', [
            [self::CREATOR_A, 333],
            [self::CREATOR_B, 667],
        ]);

        $this->command->handle('RF-P1Rf01Int00000004', $orderId, 10, 'USD');

        // Simulate drift: the immutable snapshot now disagrees with the anchor.
        db()->table('orders')->where('id', $orderId)->update(['total_minor' => 950]);

        self::assertSame(0, $this->command->handle('RF-P1Rf01Int0002Drift', $orderId, 10, 'USD'));
        self::assertContains('finance.refund_adjustment_held_anchor_drift', $this->audit->actions());

        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();
        self::assertSame(10, (int) $anchor['cumulative_buyer_refund_minor'], 'The held event did not advance the state.');

        self::assertSame(1, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->where('kind', 'refund_adjustment')->countAllResults());
    }

    public function testCouponSnapshotWithFeesIsHeldFailClosed(): void
    {
        $orderId = $this->stageCouponedOrder('FM-P1Rf01Int00000005', [
            [self::CREATOR_A, 333],
            [self::CREATOR_B, 667],
        ], itemFee: 40);

        self::assertSame(0, $this->command->handle('RF-P1Rf01Int00000005', $orderId, 10, 'USD'));
        self::assertContains('finance.refund_adjustment_held_unsupported_fee', $this->audit->actions());
        self::assertSame(0, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_entries')->countAllResults());
    }

    // ----------------------------------------------------------------
    // Staging (REAL Order module tables through the shared helper)
    // ----------------------------------------------------------------

    /**
     * @param list<array{int, int}> $items creatorId => item total minor
     */
    private function stageCouponedOrder(string $orderNumber, array $items, int $itemFee = 0): int
    {
        $buyerId = self::BUYER_ID;

        $familyOne = OrderTestDatabase::family('P1Rf01 Family One');
        $productOne = OrderTestDatabase::product(self::CREATOR_A, $familyOne, 'p1rf01-font-one');
        $licenseOne = OrderTestDatabase::licenseOption($productOne, 1);

        $familyTwo = OrderTestDatabase::family('P1Rf01 Family Two');
        $productTwo = OrderTestDatabase::product(self::CREATOR_B, $familyTwo, 'p1rf01-font-two');
        $licenseTwo = OrderTestDatabase::licenseOption($productTwo, 1);

        $subtotal = array_sum(array_map(static fn (array $item): int => $item[1], $items));

        $orderId = OrderTestDatabase::order($buyerId, $orderNumber, [
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => $subtotal,
            'discount_minor'  => 100,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'    => $subtotal - 100,
            'coupon_snapshot' => json_encode(['coupon_id' => 9, 'code' => 'P1RF01', 'funding_source' => 'platform']),
            'paid_at'        => '2026-12-18 12:05:00',
        ]);

        $itemNumber = 0;

        foreach ($items as [$creatorId, $itemTotal]) {
            $productId = $creatorId === self::CREATOR_A ? $productOne : $productTwo;
            $licenseId = $creatorId === self::CREATOR_A ? $licenseOne : $licenseTwo;

            OrderTestDatabase::item($orderId, $productId, $creatorId, $licenseId, [
                'unit_price_minor' => $itemTotal,
                'total_minor'      => $itemTotal,
                'fee_minor'        => $itemFee,
                'discount_minor'   => 0,
            ]);

            $itemNumber++;
        }

        return $orderId;
    }

    private function categorySum(string $category, string $direction, int $transactionId): int
    {
        return (int) db()->table('ledger_entries')
            ->select('COALESCE(SUM(amount_minor), 0) AS total')
            ->where('ledger_transaction_id', $transactionId)
            ->where('category', $category)
            ->where('direction', $direction)
            ->get()
            ->getRowArray()['total'];
    }

    private function orderCategorySum(int $orderId, string $category, string $direction): int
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
