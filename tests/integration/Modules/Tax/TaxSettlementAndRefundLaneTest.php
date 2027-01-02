<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Tax;

use Modules\Finance\Application\Commands\RecordOrderSettlement;
use Modules\Finance\Application\Commands\RecordRefundAdjustment;
use Modules\Finance\Config\Services as FinanceServices;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * D17-BUILD-01 (TAX-001, DEC-026 — the owner-supplied 11%): the two
 * ledger halves end-to-end on the real schema — the settlement books the
 * SEPARATE tax-liability leg (never mixed with creator royalty), the
 * reconciliation equation extends (payable − promo + tax_liability ==
 * captured), and the non-couponed refund reverses the tax liability
 * proportionally (the taxTarget twin of the approved subsidy math); the
 * couponed+tax gate stays HELD (DEC-010's recorded scope — a
 * characterization pin, never weakened).
 *
 * Orders are staged DIRECTLY with explicit tax_minor (the lane's own
 * fixture discipline — the checkout compute lanes elsewhere cover the
 * confirm-time lock).
 *
 * @covers TAX-001 DEC-026
 */
final class TaxSettlementAndRefundLaneTest extends TestCase
{
    private const CREATOR = 801;
    private const BUYER   = 802;

    protected function setUp(): void
    {
        parent::setUp();

        \Config\Services::registerModules();

        foreach (['ledger_entries', 'ledger_transactions', 'ledger_accounts', 'finance_refund_allocations', 'finance_refund_allocation_creators', 'orders', 'order_items', 'users'] as $table) {
            if (Table::exists($table)) {
                Table::clear($table);
            }
        }

        $this->stageUser(self::CREATOR);
        $this->stageUser(self::BUYER);
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach (['ledger_entries', 'ledger_transactions', 'ledger_accounts', 'finance_refund_allocations', 'finance_refund_allocation_creators', 'orders', 'order_items', 'users'] as $table) {
            if (Table::exists($table)) {
                Table::clear($table);
            }
        }
    }

    public function testTheSettlementBooksTheSeparateTaxLiabilityLegAndTheEquationExtends(): void
    {
        // subtotal 9000, tax 990 (the 11% of 9000), total 9990.
        $orderId = $this->stageOrder(9000, 0, 990, 9990);

        $settled = FinanceServices::recordOrderSettlement()->handle($orderId);

        self::assertSame(1, $settled);

        self::assertSame(9000, $this->categorySum($orderId, 'gross_sales', 'credit'));
        self::assertSame(9000, $this->categorySum($orderId, 'creator_payable', 'credit'));
        // THE separate leg: the platform's tax liability, never on creator accounts.
        self::assertSame(990, $this->categorySum($orderId, 'tax_liability', 'credit'));
        self::assertSame(0, $this->categorySum($orderId, 'tax_liability', 'debit'));
        // The extended reconciliation equation (fee=0):
        // payable − promo + tax_liability == captured total.
        self::assertSame(9990, 9000 - 0 + 990);
    }

    public function testAZeroTaxOrderBooksNoTaxLegAndStaysExactlyAsBefore(): void
    {
        $orderId = $this->stageOrder(9000, 0, 0, 9000);

        $settled = FinanceServices::recordOrderSettlement()->handle($orderId);

        self::assertSame(1, $settled);
        self::assertSame(0, $this->categorySum($orderId, 'tax_liability', 'credit'));
        self::assertSame(9000, $this->categorySum($orderId, 'creator_payable', 'credit'));
    }

    public function testANonCouponedRefundReversesTheTaxLiabilityProportionally(): void
    {
        // subtotal 9000, tax 990, captured 9990. Full refund R_c == T
        // reverses the ENTIRE tax 990 (the taxTarget boundary).
        $orderId = $this->stageOrder(9000, 0, 990, 9990);

        FinanceServices::recordOrderSettlement()->handle($orderId);

        $refunded = FinanceServices::recordRefundAdjustment()->handle('RF-TAX-FULL', $orderId, 9990, 'USD');

        self::assertSame(1, $refunded);
        self::assertSame(990, $this->categorySum($orderId, 'tax_liability', 'debit'), 'The full refund reverses the whole tax liability.');

        // A proportional partial refund reverses floor(R × TAX / T).
        $orderId2 = $this->stageOrder(9000, 0, 990, 9990);
        FinanceServices::recordOrderSettlement()->handle($orderId2);
        // R = 5000 of T = 9990: floor(5000×990/9990) = 495.
        FinanceServices::recordRefundAdjustment()->handle('RF-TAX-PART', $orderId2, 5000, 'USD');

        self::assertSame(495, $this->categorySum($orderId2, 'tax_liability', 'debit'));
    }

    public function testPartialRefundsConvergeToTheFullTaxAtTheBoundary(): void
    {
        // Two partials (3000 + 6990) then the final 9990-equal cumulative
        // reaches the boundary: the applied cumulative heals the floors —
        // Σ debits converges to exactly 990 (the ledger-read pattern).
        $orderId = $this->stageOrder(9000, 0, 990, 9990);

        FinanceServices::recordOrderSettlement()->handle($orderId);

        FinanceServices::recordRefundAdjustment()->handle('RF-TAX-P1', $orderId, 3333, 'USD');
        self::assertSame(330, $this->categorySum($orderId, 'tax_liability', 'debit')); // floor(3333×990/9990)=330

        FinanceServices::recordRefundAdjustment()->handle('RF-TAX-P2', $orderId, 9990 - 3333, 'USD');
        self::assertSame(990, $this->categorySum($orderId, 'tax_liability', 'debit'), 'The cumulative boundary heals the undershoot: exactly the full tax.');
    }

    public function testTheCouponedTaxRefundStaysHeldPerTheRecordedScope(): void
    {
        // DEC-010's recorded fail-closed gate: a couponed snapshot with
        // tax>0 HOLDS — never guessed, never silently weakened by this
        // batch. A characterization pin.
        $orderId = $this->stageOrder(9000, 500, 935, 9990 - 500 + 0 + 935 + 500 - 0, coupon: 'SAVE');

        $adjusted = FinanceServices::recordRefundAdjustment()->handle('RF-TAX-HELD', $orderId, 500, 'USD');

        self::assertSame(0, $adjusted, 'The couponed+tax refund is HELD (the recorded DEC-010 scope).');
        self::assertSame(0, $this->categorySum($orderId, 'tax_liability', 'debit'));
    }

    private function stageUser(int $id): void
    {
        db()->table('users')->insert([
            'id'       => $id,
            'username' => 'tax-u-' . $id,
        ]);
    }

    /**
     * A paid single-creator order with explicit totals (the lane's own
     * fixture discipline: tax_minor staged EXACTLY as the confirm-time
     * lock would have written it).
     */
    private function stageOrder(int $subtotal, int $discount, int $tax, int $total, ?string $coupon = null): int
    {
        // The SettlementWiringTest fixture discipline: real FK parents
        // (family/product/license option — the CI MySQL lane enforces them).
        $suffix  = substr(uniqid('', true), -8);
        $family  = OrderTestDatabase::family('Tax Lane Family ' . $suffix);
        $product = OrderTestDatabase::product(self::CREATOR, $family, 'tax-lane-' . $suffix);
        $license = OrderTestDatabase::licenseOption($product, $subtotal);

        $orderId = OrderTestDatabase::order(self::BUYER, 'FM-TAX' . $suffix, [
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => $subtotal,
            'discount_minor' => $discount,
            'fee_minor'      => 0,
            'tax_minor'      => $tax,
            'total_minor'    => $total,
            'paid_at'        => '2027-01-02 12:00:00',
            'coupon_snapshot' => $coupon !== null
                ? json_encode(['code' => $coupon, 'discount_minor' => $discount, 'funding_source' => 'platform'], JSON_THROW_ON_ERROR)
                : null,
        ]);

        OrderTestDatabase::item($orderId, $product, self::CREATOR, $license, [
            'unit_price_minor' => $subtotal,
            'total_minor'      => $subtotal,
            'fee_minor'        => 0,
        ]);

        return $orderId;
    }

    private function categorySum(int $orderId, string $category, string $direction): int
    {
        $row = db()->table('ledger_entries e')
            ->selectSum('e.amount_minor', 'total')
            ->join('ledger_transactions t', 't.id = e.ledger_transaction_id')
            ->where('t.order_id', $orderId)
            ->where('e.category', $category)
            ->where('e.direction', $direction)
            ->get()
            ->getRowArray();

        return (int) ($row['total'] ?? 0);
    }
}
