<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Modules\Finance\Application\Commands\RecordRefundAdjustment;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\OrderSnapshotProvider;
use Tests\Support\Finance\FixedClock;
use Tests\Support\Finance\SpyAuditWriter;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * P2-RR-08 integration lane (SQLite 'tests' group, REAL Finance
 * migrations + REAL Order module snapshot + REAL repositories): the
 * canonical currency validation runs BEFORE the allocation anchor and
 * every ledger write — a missing/empty/whitespace/malformed/unsupported
 * or mismatched currency can never create or mutate a
 * finance_refund_allocations anchor, a ledger transaction, a ledger
 * entry, or a ledger account, and every fail-closed outcome is an
 * AUDITABLE held event (never a silent drop) that a redelivery cannot
 * turn into a booking.
 *
 * @group Database
 *
 * @covers FIN-002 P2-RR-08
 */
final class RefundAdjustmentCurrencyGuardTest extends TestCase
{
    private const BUYER_ID  = 911;
    private const CREATOR_A = 912;
    private const CREATOR_B = 913;

    private static bool $modulesRegistered = false;

    private SpyAuditWriter $audit;

    private RecordRefundAdjustment $command;

    protected function setUp(): void
    {
        parent::setUp();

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
    // The fail-closed edges — NO persistence-layer side effect
    // ----------------------------------------------------------------

    public function testAnEmptySnapshotCurrencyIsHeldWithNoAnchorOrLedgerRow(): void
    {
        $orderId = $this->stageOrder('FM-P2RR08Int00000001');

        // The legacy/corrupt snapshot shape the real schema permits: an
        // EMPTY currency column (the RR-08 repro — the old first guard's
        // `!== ''` bypass sailed straight into the anchor path).
        $this->corruptSnapshotCurrency($orderId, '');

        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000001', $orderId, 10, 'USD'));

        $this->assertHeldWithZeroSideEffects($orderId, 'finance.refund_adjustment_held_currency_missing');
    }

    public function testAWhitespaceSnapshotCurrencyIsHeldWithNoAnchorOrLedgerRow(): void
    {
        $orderId = $this->stageOrder('FM-P2RR08Int00000002');

        $this->corruptSnapshotCurrency($orderId, '   ');

        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000002', $orderId, 10, 'USD'));

        $this->assertHeldWithZeroSideEffects($orderId, 'finance.refund_adjustment_held_currency_missing');
    }

    public function testAnEmptyEventCurrencyIsAnAuditableHeldOutcomeNotASilentDrop(): void
    {
        $orderId = $this->stageOrder('FM-P2RR08Int00000003');

        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000003', $orderId, 10, ''));

        $this->assertHeldWithZeroSideEffects($orderId, 'finance.refund_adjustment_held_currency_missing');
    }

    public function testAnUnsupportedEventCurrencyIsHeldWithNoAnchorOrLedgerRow(): void
    {
        $orderId = $this->stageOrder('FM-P2RR08Int00000004');

        // A shaped-but-unsupported code (EUR was removed from the
        // marketplace allowlist) — currency_invalid, never a booking.
        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000004', $orderId, 10, 'EUR'));

        $this->assertHeldWithZeroSideEffects($orderId, 'finance.refund_adjustment_held_currency_invalid');
    }

    public function testAMalformedEventCurrencyIsHeldWithNoAnchorOrLedgerRow(): void
    {
        $orderId = $this->stageOrder('FM-P2RR08Int00000005');

        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000005', $orderId, 10, 'USDX'));

        $this->assertHeldWithZeroSideEffects($orderId, 'finance.refund_adjustment_held_currency_invalid');
    }

    public function testAMismatchedValidCurrencyIsHeldWithNoAnchorOrLedgerRow(): void
    {
        $orderId = $this->stageOrder('FM-P2RR08Int00000006'); // USD snapshot

        // Both codes are canonical and supported — they simply disagree:
        // currency_mismatch, never a cross-currency anchor.
        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000006', $orderId, 10000, 'IDR'));

        $this->assertHeldWithZeroSideEffects($orderId, 'finance.refund_adjustment_held_currency_mismatch');
    }

    // ----------------------------------------------------------------
    // Redelivery / replay + the valid event still books exactly once
    // ----------------------------------------------------------------

    public function testAHeldOutcomeMutatesNothingOnRedeliveryAndStillBooksNothing(): void
    {
        $orderId = $this->stageOrder('FM-P2RR08Int00000007');

        $this->corruptSnapshotCurrency($orderId, '');

        // Two deliveries of the same invalid event: each is an auditable
        // held outcome; neither creates or mutates anything.
        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000007', $orderId, 10, 'USD'));
        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000007', $orderId, 10, 'USD'));

        self::assertSame(0, (int) db()->table('finance_refund_allocations')->where('order_id', $orderId)->countAllResults(), 'The held redelivery never created an anchor.');
        self::assertSame(0, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults(), 'No ledger transaction was ever appended.');

        $held = array_values(array_filter($this->audit->actions(), static fn (string $a): bool => $a === 'finance.refund_adjustment_held_currency_missing'));

        self::assertCount(2, $held, 'Each held delivery carries its own durable audit signal.');

        // The snapshot is repaired (the operator corrected the order row):
        // a LATER valid event still books its own correct single allocation.
        $this->repairSnapshotCurrency($orderId, 'USD');

        self::assertSame(2, $this->command->handle('RF-P2RR08Int00000008', $orderId, 10, 'USD'), 'A valid event after the held redelivery still books.');

        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();

        self::assertNotNull($anchor, 'The valid event created the anchor.');
        self::assertSame('USD', (string) $anchor['currency'], 'The anchor carries the canonical currency.');
        self::assertSame(10, (int) $anchor['cumulative_buyer_refund_minor'], 'Exactly one valid allocation — the invalid redeliveries consumed no capacity.');
        self::assertSame(1, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults(), 'Exactly ONE booked adjustment — the valid one.');
    }

    public function testAnInvalidEventAfterAValidBookingNeverMutatesTheAnchorOrLedger(): void
    {
        $orderId = $this->stageOrder('FM-P2RR08Int00000009');

        // The FIRST, valid event books its allocation.
        self::assertSame(2, $this->command->handle('RF-P2RR08Int00000009', $orderId, 10, 'USD'));

        // A later INVALID event (mismatched valid code) can never advance
        // another currency's anchor or append a second transaction.
        self::assertSame(0, $this->command->handle('RF-P2RR08Int00000010', $orderId, 5, 'IDR'));

        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();

        self::assertSame('USD', (string) $anchor['currency']);
        self::assertSame(10, (int) $anchor['cumulative_buyer_refund_minor'], 'The invalid event advanced nothing.');
        self::assertSame(1, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults(), 'Still exactly one booked adjustment.');

        $transaction = db()->table('ledger_transactions')->where('order_id', $orderId)->get()->getRowArray();

        self::assertSame('USD', (string) $transaction['currency'], 'The booked transaction carries the canonical currency.');
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    private function stageOrder(string $orderNumber): int
    {
        $familyA = OrderTestDatabase::family('P2RR08 Family One');
        $productA = OrderTestDatabase::product(self::CREATOR_A, $familyA, 'p2rr08-font-one');
        $licenseA = OrderTestDatabase::licenseOption($productA, 1);

        $familyB = OrderTestDatabase::family('P2RR08 Family Two');
        $productB = OrderTestDatabase::product(self::CREATOR_B, $familyB, 'p2rr08-font-two');
        $licenseB = OrderTestDatabase::licenseOption($productB, 1);

        $orderId = OrderTestDatabase::order(self::BUYER_ID, $orderNumber, [
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 1000,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 1000,
            'paid_at'        => '2026-12-18 12:05:00',
        ]);

        OrderTestDatabase::item($orderId, $productA, self::CREATOR_A, $licenseA, [
            'unit_price_minor' => 333,
            'total_minor'      => 333,
            'fee_minor'        => 0,
            'discount_minor'   => 0,
        ]);

        OrderTestDatabase::item($orderId, $productB, self::CREATOR_B, $licenseB, [
            'unit_price_minor' => 667,
            'total_minor'      => 667,
            'fee_minor'        => 0,
            'discount_minor'   => 0,
        ]);

        return $orderId;
    }

    /**
     * Corrupt the order snapshot's currency column to the given legacy
     * shape (the real schema's CHAR(3) column permits the empty string —
     * the RR-08 repro posture; NULL is additionally covered by the unit
     * lane against the in-memory snapshot seam).
     */
    private function corruptSnapshotCurrency(int $orderId, string $currency): void
    {
        db()->table('orders')->where('id', $orderId)->update(['currency' => $currency]);
    }

    private function repairSnapshotCurrency(int $orderId, string $currency): void
    {
        db()->table('orders')->where('id', $orderId)->update(['currency' => $currency]);
    }

    /**
     * The zero-side-effect proof on the REAL schema: no allocation
     * anchor, no ledger transaction, no ledger entry, no ledger account
     * mutation — and the held outcome IS auditable.
     */
    private function assertHeldWithZeroSideEffects(int $orderId, string $heldAction): void
    {
        self::assertContains($heldAction, $this->audit->actions(), 'The fail-closed outcome is an auditable held event — never a silent drop.');

        self::assertSame(0, (int) db()->table('finance_refund_allocations')->where('order_id', $orderId)->countAllResults(), 'No allocation anchor was created.');
        self::assertSame(0, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults(), 'No ledger transaction was appended.');

        // No ledger entry or account side effect anywhere in the schema
        // (freshly truncated per test: zero rows expected, not just
        // unchanged).
        self::assertSame(0, (int) db()->table('ledger_entries')->countAllResults(), 'No ledger entry exists.');
        self::assertSame(0, (int) db()->table('ledger_accounts')->countAllResults(), 'No ledger account was created as a side effect.');
    }
}
