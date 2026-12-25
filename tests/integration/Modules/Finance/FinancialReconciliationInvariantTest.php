<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Finance;

use Modules\Finance\Application\Commands\RecordOrderSettlement;
use Modules\Finance\Application\Commands\RecordRefundAdjustment;
use Modules\Finance\Infrastructure\DatabaseProvider;
use Modules\Finance\Infrastructure\OrderSnapshotProvider;
use Modules\Order\Application\Contracts\OrderSnapshotQueryInterface;
use Modules\Order\Application\DTO\OrderWithItems;
use Tests\Support\Finance\FixedClock;
use Tests\Support\Finance\SpyAuditWriter;
use Tests\Support\Order\OrderTestDatabase;
use Tests\Support\TestCase;

/**
 * FIN-CP02 Task 2 — the INDEPENDENT reconciliation oracle (REC-01..REC-12).
 *
 * Expected money results are computed by a TEST-SIDE oracle (oracleSubsidyTarget
 * / oracleCreatorReversalTarget / oracleAllocate + hand-computed literals) —
 * the production RefundAllocationMath / RecordOrderSettlement arithmetic is
 * never called to produce an expectation; the commands only produce the
 * ACTUAL ledger that the oracle reconciles against.
 *
 * Ledger model note (audit finding, see docs/audit/FIN-CP02/REA-MAP.md F14):
 * this ledger is a T-ACCOUNT design — the platform wallet balances per
 * posting (its residual balance = the outstanding subsidy exposure), and
 * creator accounts carry credit balances = payables. The global
 * "debit == credit per transaction" reading does NOT hold (a 2-creator
 * settlement posts debits G+F vs credits 2G); the enforced conservation is:
 *   Σcredits − Σdebits == Σ creator account balances − platform promotion_expense net
 * which this oracle asserts globally, alongside the buyer-cash equations.
 *
 * Runs on the REAL migrated Finance + Order schema (SQLite 'tests' lane;
 * physical uniques and MySQL 8.4 contention are covered by the dedicated
 * integration/MySQL lanes).
 *
 * @group Database
 *
 * @covers FIN-CP02 REC-01..REC-12
 */
final class FinancialReconciliationInvariantTest extends TestCase
{
    private const BUYER_ID  = 911;
    private const CREATOR_A = 912;
    private const CREATOR_B = 913;

    private static bool $modulesRegistered = false;

    private SpyAuditWriter $audit;

    private RecordOrderSettlement $settle;

    private RecordRefundAdjustment $adjust;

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
        $this->settle  = new RecordOrderSettlement(
            (new OrderSnapshotProvider())->orderSnapshotQuery(),
            DatabaseProvider::commissionRuleRepository(),
            DatabaseProvider::ledgerAccountRepository(),
            DatabaseProvider::ledgerTransactionRepository(),
            $this->audit,
            new FixedClock(),
        );
        $this->adjust = new RecordRefundAdjustment(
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
    // REC-01 — paid order without coupon: capture == ledger settlement
    // ----------------------------------------------------------------

    public function testREC01PlainOrderReconcilesToTheCapturedTotal(): void
    {
        $orderId = $this->stageOrder('FM-Rec01Plain0000000001', [[self::CREATOR_A, 900]], 0);

        self::assertSame(1, $this->settle->handle($orderId));

        // Oracle (hand-computed): creator gross 900, fee 0 → payable 900;
        // platform wallet balanced (900 debit == 900 payable credit); no
        // subsidy leg. Captured total == payable.
        self::assertSame(900, $this->orderCategorySum($orderId, 'gross_sales', 'debit'));
        self::assertSame(900, $this->orderCategorySum($orderId, 'gross_sales', 'credit'));
        self::assertSame(900, $this->orderCategorySum($orderId, 'creator_payable', 'credit'));
        self::assertSame(0, $this->orderCategorySum($orderId, 'promotion_expense', 'debit'));
        self::assertSame(900, $this->creatorAccountBalance(self::CREATOR_A), 'Creator payable == captured total.');

        $this->assertEveryTransactionIsSingleCurrency();
        $this->assertGlobalReconciliationEquation();
        $this->assertEveryAllocationRespectsTheCap();
    }

    // ----------------------------------------------------------------
    // REC-02 — platform-funded coupon: subsidy expense recorded
    // ----------------------------------------------------------------

    public function testREC02PlatformFundedCouponBooksTheSubsidyExpense(): void
    {
        $orderId = $this->stageOrder('FM-Rec02Coupon000000001', [[self::CREATOR_A, 1000]], 100);

        self::assertSame(1, $this->settle->handle($orderId));

        // Oracle: G=1000, D=100, T=900. Creator whole on the UNdiscounted
        // gross; the platform books its funding cost explicitly.
        self::assertSame(1000, $this->creatorAccountBalance(self::CREATOR_A));
        self::assertSame(100, $this->orderCategorySum($orderId, 'promotion_expense', 'debit'));

        // THE buyer-cash equation: payable credits (1000) − promo debits (100) == 900 == T.
        self::assertSame(
            900,
            $this->orderCategorySum($orderId, 'creator_payable', 'credit')
                - $this->orderCategorySum($orderId, 'promotion_expense', 'debit'),
        );

        $this->assertEveryTransactionIsSingleCurrency();
        $this->assertGlobalReconciliationEquation();
    }

    // ----------------------------------------------------------------
    // REC-03 — multi-creator order: exact allocation in minor units
    // ----------------------------------------------------------------

    public function testREC03MultiCreatorAllocationIsExactInMinorUnits(): void
    {
        $orderId = $this->stageOrder(
            'FM-Rec03Multi00000000001',
            [[self::CREATOR_A, 333], [self::CREATOR_B, 667]],
            100,
        );

        self::assertSame(2, $this->settle->handle($orderId));

        // Oracle: per-creator payable = own gross (fee 0): A 333, B 667.
        self::assertSame(333, $this->creatorAccountBalance(self::CREATOR_A));
        self::assertSame(667, $this->creatorAccountBalance(self::CREATOR_B));
        self::assertSame(1000, $this->orderCategorySum($orderId, 'creator_payable', 'credit'));

        // Buyer-cash equation again nets to T = 900.
        self::assertSame(
            900,
            $this->orderCategorySum($orderId, 'creator_payable', 'credit')
                - $this->orderCategorySum($orderId, 'promotion_expense', 'debit'),
        );

        $this->assertEveryTransactionIsSingleCurrency();
        $this->assertGlobalReconciliationEquation();
    }

    // ----------------------------------------------------------------
    // REC-04 — full refund: cumulative reversal == captured value
    // ----------------------------------------------------------------

    public function testREC04FullRefundReversesTheWholeCapturedValue(): void
    {
        $orderId = $this->stageOrder(
            'FM-Rec04Full000000000001',
            [[self::CREATOR_A, 333], [self::CREATOR_B, 667]],
            100,
        );

        $this->settle->handle($orderId);
        self::assertSame(2, $this->adjust->handle('RF-Rec04FullRefund0001', $orderId, 900, 'USD'));

        // Oracle: R_c = 900 == T → subsidy target D = 100; creator target
        // 1000; allocation basis {A:333, B:667} → A 333, B 667.
        $expectedSubsidy = $this->oracleSubsidyTarget(900, 100, 900);
        $expectedTotal   = $this->oracleCreatorReversalTarget(900, 100, 900);
        $expected        = $this->oracleAllocate($expectedTotal, [self::CREATOR_A => 333, self::CREATOR_B => 667]);

        self::assertSame(100, $expectedSubsidy);
        self::assertSame(1000, $expectedTotal);
        self::assertSame([self::CREATOR_A => 333, self::CREATOR_B => 667], $expected);

        self::assertSame(0, $this->creatorAccountBalance(self::CREATOR_A), 'Creator A payable fully reversed.');
        self::assertSame(0, $this->creatorAccountBalance(self::CREATOR_B), 'Creator B payable fully reversed.');
        self::assertSame(0, $this->netPromotionExpenseFor($orderId), 'Subsidy fully reversed.');

        // The invariant: creator reversals − subsidy reversal == buyer cash.
        self::assertSame(
            900,
            $this->orderCategorySum($orderId, 'refund', 'debit')
                - $this->orderCategorySum($orderId, 'promotion_expense', 'credit'),
        );

        $this->assertEveryTransactionIsSingleCurrency();
        $this->assertGlobalReconciliationEquation();
        $this->assertEveryAllocationRespectsTheCap();
    }

    // ----------------------------------------------------------------
    // REC-05 — multiple partial refunds: partition equivalence
    // ----------------------------------------------------------------

    public function testREC05PartialRefundsConvergeExactly(): void
    {
        $partitioned = $this->stageOrder(
            'FM-Rec05Part000000000001',
            [[self::CREATOR_A, 333], [self::CREATOR_B, 667]],
            100,
        );
        $aggregated = $this->stageOrder(
            'FM-Rec05Agg0000000000001',
            [[self::CREATOR_A, 333], [self::CREATOR_B, 667]],
            100,
        );

        $this->settle->handle($partitioned);
        $this->settle->handle($aggregated);

        foreach ([10, 20, 30] as $i => $amount) {
            $this->adjust->handle('RF-Rec05PartRefund000' . ($i + 1), $partitioned, $amount, 'USD');
        }

        $this->adjust->handle('RF-Rec05AggRefund00001', $aggregated, 60, 'USD');

        // Oracle for R_c = 60, D = 100, T = 900:
        // subsidy floor(60*100/900) = 6; creator target 66;
        // allocation basis {A:333, B:667} → A floor(66*333/1000) = 21, B 45.
        $expectedSubsidy = $this->oracleSubsidyTarget(60, 100, 900);
        $expectedTotal   = $this->oracleCreatorReversalTarget(60, 100, 900);
        $expected        = $this->oracleAllocate($expectedTotal, [self::CREATOR_A => 333, self::CREATOR_B => 667]);

        self::assertSame(6, $expectedSubsidy);
        self::assertSame(66, $expectedTotal);
        self::assertSame([self::CREATOR_A => 21, self::CREATOR_B => 45], $expected);

        foreach ([$partitioned, $aggregated] as $orderId) {
            $anchor = $this->anchorFor($orderId);

            self::assertSame(60, (int) $anchor['cumulative_buyer_refund_minor']);
            self::assertSame($expectedSubsidy, (int) $anchor['cumulative_subsidy_reversal_minor']);
            self::assertSame($expectedTotal, (int) $anchor['cumulative_creator_reversal_minor']);

            self::assertSame(
                $expected,
                $this->appliedPerCreator((int) $anchor['id']),
            );
        }

        // Per-creator payable, per order: 333 − 21 == 312 / 667 − 45 == 622 —
        // identical between the partitioned and the aggregated delivery.
        self::assertSame(333 - 21, $this->creatorAccountBalance(self::CREATOR_A, $partitioned));
        self::assertSame(333 - 21, $this->creatorAccountBalance(self::CREATOR_A, $aggregated));
        self::assertSame(667 - 45, $this->creatorAccountBalance(self::CREATOR_B, $partitioned));
        self::assertSame(667 - 45, $this->creatorAccountBalance(self::CREATOR_B, $aggregated));

        // Partition equivalence: [10,20,30] converged to the same totals as [60].
        self::assertSame(
            $this->orderCategorySum($partitioned, 'refund', 'debit'),
            $this->orderCategorySum($aggregated, 'refund', 'debit'),
        );
        self::assertSame(
            $this->orderCategorySum($partitioned, 'promotion_expense', 'credit'),
            $this->orderCategorySum($aggregated, 'promotion_expense', 'credit'),
        );

        $this->assertGlobalReconciliationEquation();
        $this->assertEveryAllocationRespectsTheCap();
    }

    // ----------------------------------------------------------------
    // REC-06 — out-of-order delivery: same final totals as in-order
    // ----------------------------------------------------------------

    public function testREC06OutOfOrderEventsConvergeToTheSameTotals(): void
    {
        $inOrder    = $this->stageOrder('FM-Rec06In0000000000001', [[self::CREATOR_A, 333], [self::CREATOR_B, 667]], 100);
        $outOfOrder = $this->stageOrder('FM-Rec06Out000000000001', [[self::CREATOR_A, 333], [self::CREATOR_B, 667]], 100);

        $this->settle->handle($inOrder);
        $this->settle->handle($outOfOrder);

        foreach ([10, 20, 30] as $i => $amount) {
            $this->adjust->handle('RF-Rec06InRefund0000' . ($i + 1), $inOrder, $amount, 'USD');
        }

        // Out-of-order: largest first, smallest last.
        $this->adjust->handle('RF-Rec06OutRefund003', $outOfOrder, 30, 'USD');
        $this->adjust->handle('RF-Rec06OutRefund001', $outOfOrder, 10, 'USD');
        $this->adjust->handle('RF-Rec06OutRefund002', $outOfOrder, 20, 'USD');

        $inAnchor    = $this->anchorFor($inOrder);
        $outAnchor   = $this->anchorFor($outOfOrder);

        self::assertSame($inAnchor['cumulative_buyer_refund_minor'], $outAnchor['cumulative_buyer_refund_minor']);
        self::assertSame($inAnchor['cumulative_subsidy_reversal_minor'], $outAnchor['cumulative_subsidy_reversal_minor']);
        self::assertSame($inAnchor['cumulative_creator_reversal_minor'], $outAnchor['cumulative_creator_reversal_minor']);
        self::assertSame(
            $this->appliedPerCreator((int) $inAnchor['id']),
            $this->appliedPerCreator((int) $outAnchor['id']),
        );

        $this->assertGlobalReconciliationEquation();
    }

    // ----------------------------------------------------------------
    // REC-07 — duplicate refund event: no additional booking
    // ----------------------------------------------------------------

    public function testREC07DuplicateRefundEventBooksNothingNew(): void
    {
        $orderId = $this->stageOrder('FM-Rec07Dup000000000001', [[self::CREATOR_A, 333], [self::CREATOR_B, 667]], 100);
        $this->settle->handle($orderId);

        self::assertSame(2, $this->adjust->handle('RF-Rec07DupRefund0001', $orderId, 10, 'USD'));

        $beforeTx   = (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults();
        $beforeSum  = $this->orderCategorySum($orderId, 'refund', 'debit');

        self::assertSame(0, $this->adjust->handle('RF-Rec07DupRefund0001', $orderId, 10, 'USD'), 'Duplicate event is a committed no-op.');

        self::assertSame($beforeTx, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults());
        self::assertSame($beforeSum, $this->orderCategorySum($orderId, 'refund', 'debit'));
    }

    // ----------------------------------------------------------------
    // REC-08 — duplicate settlement event: no second settlement
    // ----------------------------------------------------------------

    public function testREC08DuplicateSettlementEventBooksNothingNew(): void
    {
        $orderId = $this->stageOrder('FM-Rec08Dup000000000001', [[self::CREATOR_A, 900]], 0);

        self::assertSame(1, $this->settle->handle($orderId));
        $beforeTx = (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults();
        $beforeEntries = (int) db()->table('ledger_entries')->countAllResults();

        self::assertSame(0, $this->settle->handle($orderId), 'Idempotent per (order_id, order_settlement).');

        self::assertSame($beforeTx, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults());
        self::assertSame($beforeEntries, (int) db()->table('ledger_entries')->countAllResults());
    }

    // ----------------------------------------------------------------
    // REC-09 — unsupported currency: no anchor or ledger side effect
    // ----------------------------------------------------------------

    public function testREC09UnsupportedCurrencyHasNoSideEffects(): void
    {
        $orderId = $this->stageOrder('FM-Rec09Cur000000000001', [[self::CREATOR_A, 900]], 0);
        $this->settle->handle($orderId);

        self::assertSame(0, $this->adjust->handle('RF-Rec09CurRefund0001', $orderId, 100, 'EUR'));

        self::assertContains('finance.refund_adjustment_held_currency_invalid', $this->audit->actions());
        self::assertSame(1, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults(), 'Only the settlement transaction exists.');
        self::assertSame(0, (int) db()->table('finance_refund_allocations')->where('order_id', $orderId)->countAllResults(), 'No allocation anchor was created.');
        self::assertSame(900, $this->creatorAccountBalance(self::CREATOR_A, $orderId));
    }

    // ----------------------------------------------------------------
    // REC-10 — invalid / missing currency: fail closed
    // ----------------------------------------------------------------

    public function testREC10MissingAndInvalidCurrencyFailClosed(): void
    {
        $orderId = $this->stageOrder('FM-Rec10Inv000000000001', [[self::CREATOR_A, 900]], 0);
        $this->settle->handle($orderId);

        self::assertSame(0, $this->adjust->handle('RF-Rec10InvRefund0001', $orderId, 100, ''));
        self::assertSame(0, $this->adjust->handle('RF-Rec10InvRefund0002', $orderId, 100, 'us'));

        self::assertContains('finance.refund_adjustment_held_currency_missing', $this->audit->actions());
        self::assertContains('finance.refund_adjustment_held_currency_invalid', $this->audit->actions());
        self::assertSame(1, (int) db()->table('ledger_transactions')->where('order_id', $orderId)->countAllResults());
        self::assertSame(0, (int) db()->table('finance_refund_allocations')->where('order_id', $orderId)->countAllResults());
    }

    // ----------------------------------------------------------------
    // REC-11 — unknown coupon funding source
    // ----------------------------------------------------------------

    /**
     * FIN-CP02/F01 REMEDIATED (plan docs/plans/2026-12-25-fin-cp02-f01-coupon-snapshot-projection-remediation.md):
     * the production OrderSnapshotQuery seam now projects the stored
     * coupon_snapshot decoded, so the unknown-funding HOLD guard FIRES
     * over the real seam — an order whose snapshot carries a non-platform
     * funding source never settles, books zero ledger movement, and the
     * hold is audited + visible. (Pre-remediation posture, kept as
     * history: the seam omitted the field and every couponed order
     * settled under the ADR-0019 platform policy.)
     */
    public function testREC11UnknownFundingSourceIsHeldOverTheProductionSeam(): void
    {
        $orderId = $this->stageOrder('FM-Rec11Fund00000000001', [[self::CREATOR_A, 1000]], 100, fundingSource: 'merchant');

        self::assertSame(0, $this->settle->handle($orderId), 'The guard now sees the stored funding_source over the real seam.');

        self::assertContains('finance.settlement_held_unknown_funding', $this->audit->actions());
        self::assertSame(0, $this->creatorAccountBalance(self::CREATOR_A), 'No settlement booked for a held funding source.');
        self::assertSame(0, $this->orderCategorySum($orderId, 'promotion_expense', 'debit'), 'Zero ledger movement — never a silent zero discount.');
    }

    /**
     * Guard reachability with the field present (stub-injected snapshot):
     * post-F01-remediation BOTH lanes hold — the production seam above
     * (real projection) and this stub lane agree on the held outcome.
     */
    public function testREC11UnknownFundingSourceIsHeldWhenTheSnapshotCarriesIt(): void
    {
        $items = [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 1000, 'fee_minor' => 0],
        ];
        $order = new OrderWithItems(
            77,
            'FM-Rec11Guard0000000001',
            [
                'id'             => 77,
                'status'         => 'paid',
                'currency'       => 'USD',
                'subtotal_minor' => 1000,
                'discount_minor' => 100,
                'fee_minor'      => 0,
                'tax_minor'      => 0,
                'total_minor'    => 900,
                'coupon_snapshot' => ['coupon_id' => 9, 'code' => 'REC11', 'funding_source' => 'merchant'],
            ],
            $items,
        );

        $stubQuery = new class ($order) implements OrderSnapshotQueryInterface {
            public function __construct(private readonly OrderWithItems $order)
            {
            }

            public function orderWithItems(int $orderId): ?OrderWithItems
            {
                return $this->order;
            }

            public function orderWithItemsByNumber(string $orderNumber): ?OrderWithItems
            {
                return null;
            }
        };

        $command = new RecordOrderSettlement(
            $stubQuery,
            DatabaseProvider::commissionRuleRepository(),
            DatabaseProvider::ledgerAccountRepository(),
            DatabaseProvider::ledgerTransactionRepository(),
            $this->audit,
            new FixedClock(),
        );

        self::assertSame(0, $command->handle(77));
        self::assertContains('finance.settlement_held_unknown_funding', $this->audit->actions());
        self::assertSame(0, (int) db()->table('ledger_transactions')->countAllResults());
        self::assertSame(0, (int) db()->table('ledger_entries')->countAllResults());
    }

    // ----------------------------------------------------------------
    // REC-12 — unresolved cases never falsely settle
    // ----------------------------------------------------------------

    public function testREC12UnresolvedCasesNeverFalselySettle(): void
    {
        // (a) An order that never reached a paid state settles nothing.
        $pending = $this->stageOrder('FM-Rec12Pend000000000001', [[self::CREATOR_A, 900]], 0, status: 'pending_payment');

        self::assertSame(0, $this->settle->handle($pending));
        self::assertSame(0, (int) db()->table('ledger_transactions')->countAllResults());

        // (b) A cancelled order never settles either.
        $cancelled = $this->stageOrder('FM-Rec12Canc000000000001', [[self::CREATOR_A, 900]], 0, status: 'cancelled');

        self::assertSame(0, $this->settle->handle($cancelled));

        // (c) A held adjustment (currency mismatch) leaves no movement —
        // the money stays un-booked until resolution.
        $paid = $this->stageOrder('FM-Rec12Paid000000000001', [[self::CREATOR_A, 900]], 0);
        $this->settle->handle($paid);

        self::assertSame(0, $this->adjust->handle('RF-Rec12HeldRefund0001', $paid, 900, 'IDR'));

        self::assertSame(900, $this->creatorAccountBalance(self::CREATOR_A), 'No false reversal.');
        self::assertSame(0, (int) db()->table('finance_refund_allocations')->where('order_id', $paid)->countAllResults());
    }

    // ----------------------------------------------------------------
    // FIN-INV-04 design posture — audit finding F14 (living evidence)
    // ----------------------------------------------------------------

    /**
     * The ledger is a T-ACCOUNT design, NOT globally-balanced double-entry:
     * a plain 900 settlement posts credits 1800 vs debits 900 — the open
     * 900 is exactly the creator-payable claim. FIN-INV-04's literal
     * per-transaction “Σ debit == Σ credit” reading does NOT hold by design;
     * the enforced laws are the per-account wallet balance, the buyer-cash
     * equations, and the T-account conservation asserted above. Owner
     * decision required: accept the T-model (documented) or migrate to a
     * globally-balanced chart of accounts (see docs/audit/FIN-CP02/REA-MAP.md F14).
     */
    public function testLedgerDesignIsTAccountNotGloballyBalancedDoubleEntry(): void
    {
        $orderId = $this->stageOrder('FM-RecF14Posture00000001', [[self::CREATOR_A, 900]], 0);

        $this->settle->handle($orderId);

        $db      = db();
        $credits = (int) $db->query('SELECT COALESCE(SUM(amount_minor), 0) AS s FROM ' . $db->DBPrefix . 'ledger_entries WHERE direction = \'credit\'')->getRowArray()['s'];
        $debits  = (int) $db->query('SELECT COALESCE(SUM(amount_minor), 0) AS s FROM ' . $db->DBPrefix . 'ledger_entries WHERE direction = \'debit\'')->getRowArray()['s'];

        self::assertSame(900, $debits);
        self::assertSame(1800, $credits, 'F14: 2× imbalance by design — the payable claim carries the difference.');
        self::assertSame(900, $credits - $debits, 'The open balance IS the outstanding payable claim.');

        $this->assertGlobalReconciliationEquation();
    }

    // =================================================================
    // The independent oracle (TEST-SIDE arithmetic — no production code)
    // =================================================================

    /** Cumulative subsidy target: D at R_c == T, else floor(R_c·D/T). */
    private function oracleSubsidyTarget(int $cumulativeBuyerRefund, int $discount, int $captured): int
    {
        return $cumulativeBuyerRefund >= $captured
            ? $discount
            : intdiv($cumulativeBuyerRefund * $discount, $captured);
    }

    /** Cumulative creator-reversal target: R_c + subsidy target. */
    private function oracleCreatorReversalTarget(int $cumulativeBuyerRefund, int $discount, int $captured): int
    {
        return $cumulativeBuyerRefund + $this->oracleSubsidyTarget($cumulativeBuyerRefund, $discount, $captured);
    }

    /**
     * Deterministic allocation over the gross basis: ascending creator id,
     * floor shares for every non-final creator, the final creator receives
     * the exact remainder — sum always equals the target.
     *
     * @param array<int, int> $grossBasisByCreator creator id => gross minor
     *
     * @return array<int, int> creator id => allocated minor
     */
    private function oracleAllocate(int $target, array $grossBasisByCreator): array
    {
        \ksort($grossBasisByCreator);

        $basisTotal = \array_sum($grossBasisByCreator);
        $ids        = \array_keys($grossBasisByCreator);
        $finalId    = \array_pop($ids);
        $allocated  = [];
        $consumed   = 0;

        foreach ($ids as $creatorId) {
            $share            = \intdiv($target * $grossBasisByCreator[$creatorId], $basisTotal);
            $allocated[$creatorId] = $share;
            $consumed         += $share;
        }

        $allocated[$finalId] = $target - $consumed;

        return $allocated;
    }

    // =================================================================
    // Global invariant helpers (raw-SQL reconciliation, no repositories)
    // =================================================================

    /**
     * FIN-INV-11 guard: every posted ledger transaction carries exactly ONE
     * currency (no cross-currency balancing anywhere in the book).
     */
    private function assertEveryTransactionIsSingleCurrency(): void
    {
        $db  = db();
        $bad = $db->query(
            'SELECT txn.id FROM ' . $db->DBPrefix . 'ledger_transactions txn'
            . ' JOIN ' . $db->DBPrefix . 'ledger_entries entry ON entry.ledger_transaction_id = txn.id'
            . ' GROUP BY txn.id HAVING COUNT(DISTINCT entry.currency) > 1',
        )->getResultArray();

        self::assertSame([], $bad, 'Every ledger transaction is single-currency.');
    }

    /**
     * The T-account conservation law (the design's global invariant):
     *   Σ credits − Σ debits == Σ creator_payable credits − outstanding subsidy,
     * where outstanding subsidy = Σ promotion_expense debits − credits.
     *
     * (The mirrored families — gross, fee, refund, payout — pair debit-with-credit
     * across accounts and cancel; only the payable credits and the promo legs
     * carry open balances. This is NOT the classic globally-balanced
     * double-entry reading of FIN-INV-04 — see F14 in the REA map.)
     */
    private function assertGlobalReconciliationEquation(): void
    {
        $db = db();

        $credits = (int) $db->query('SELECT COALESCE(SUM(amount_minor), 0) AS s FROM ' . $db->DBPrefix . 'ledger_entries WHERE direction = \'credit\'')->getRowArray()['s'];
        $debits  = (int) $db->query('SELECT COALESCE(SUM(amount_minor), 0) AS s FROM ' . $db->DBPrefix . 'ledger_entries WHERE direction = \'debit\'')->getRowArray()['s'];

        $payableCredits = (int) $db->query(
            'SELECT COALESCE(SUM(entry.amount_minor), 0) AS s FROM ' . $db->DBPrefix . 'ledger_entries entry'
            . ' WHERE entry.category = \'creator_payable\' AND entry.direction = \'credit\'',
        )->getRowArray()['s'];

        $outstandingSubsidy = (int) $db->query(
            'SELECT COALESCE(SUM(CASE WHEN entry.direction = \'debit\' THEN entry.amount_minor ELSE -entry.amount_minor END), 0) AS s'
            . ' FROM ' . $db->DBPrefix . 'ledger_entries entry WHERE entry.category = \'promotion_expense\'',
        )->getRowArray()['s'];

        self::assertSame(
            $payableCredits - $outstandingSubsidy,
            $credits - $debits,
            'T-account conservation: net credits == outstanding payable claims − outstanding subsidy.',
        );
    }

    /** FIN-INV-07 guard: cumulative buyer refund never exceeds the captured total. */
    private function assertEveryAllocationRespectsTheCap(): void
    {
        $db   = db();
        $rows = $db->query(
            'SELECT order_id, cumulative_buyer_refund_minor, captured_total_minor'
            . ' FROM ' . $db->DBPrefix . 'finance_refund_allocations'
            . ' WHERE cumulative_buyer_refund_minor > captured_total_minor',
        )->getResultArray();

        self::assertSame([], $rows, 'No allocation exceeds the captured refundable amount.');
    }

    // =================================================================
    // Staging (REAL Order module tables through the shared helper)
    // =================================================================

    /**
     * @param list<array{int, int}> $items creator id => item gross minor
     */
    private function stageOrder(
        string $orderNumber,
        array $items,
        int $discount,
        string $status = 'paid',
        string $fundingSource = 'platform',
    ): int {
        $familyOne   = OrderTestDatabase::family('RecCP02 Family One ' . $orderNumber);
        $productOne  = OrderTestDatabase::product(self::CREATOR_A, $familyOne, 'rec02-font-one-' . $orderNumber);
        $licenseOne  = OrderTestDatabase::licenseOption($productOne, 1);

        $familyTwo   = OrderTestDatabase::family('RecCP02 Family Two ' . $orderNumber);
        $productTwo  = OrderTestDatabase::product(self::CREATOR_B, $familyTwo, 'rec02-font-two-' . $orderNumber);
        $licenseTwo  = OrderTestDatabase::licenseOption($productTwo, 1);

        $subtotal = \array_sum(\array_map(static fn (array $item): int => $item[1], $items));

        $orderId = OrderTestDatabase::order(self::BUYER_ID, $orderNumber, [
            'status'          => $status,
            'currency'        => 'USD',
            'subtotal_minor'  => $subtotal,
            'discount_minor'  => $discount,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'     => $subtotal - $discount,
            'coupon_snapshot' => $discount > 0
                ? \json_encode(['coupon_id' => 9, 'code' => 'REC02', 'funding_source' => $fundingSource])
                : null,
            'paid_at'         => '2026-12-18 12:05:00',
        ]);

        foreach ($items as [$creatorId, $itemTotal]) {
            $productId = $creatorId === self::CREATOR_A ? $productOne : $productTwo;
            $licenseId = $creatorId === self::CREATOR_A ? $licenseOne : $licenseTwo;

            OrderTestDatabase::item($orderId, $productId, $creatorId, $licenseId, [
                'unit_price_minor' => $itemTotal,
                'total_minor'      => $itemTotal,
                'fee_minor'        => 0,
                'discount_minor'   => 0,
            ]);
        }

        return $orderId;
    }

    // =================================================================
    // Raw-table readers
    // =================================================================

    private function creatorAccountBalance(int $creatorId, ?int $restrictToOrder = null): int
    {
        $db  = db();
        $sql = 'SELECT COALESCE(SUM(CASE WHEN entry.direction = \'credit\' THEN entry.amount_minor ELSE -entry.amount_minor END), 0) AS s'
            . ' FROM ' . $db->DBPrefix . 'ledger_entries entry'
            . ' JOIN ' . $db->DBPrefix . 'ledger_accounts acct ON acct.id = entry.ledger_account_id'
            . ' WHERE acct.owner_type = \'creator\' AND acct.creator_id = ' . (int) $creatorId;

        if ($restrictToOrder !== null) {
            $sql .= ' AND entry.ledger_transaction_id IN (SELECT id FROM ' . $db->DBPrefix . 'ledger_transactions WHERE order_id = ' . (int) $restrictToOrder . ')';
        }

        return (int) $db->query($sql)->getRowArray()['s'];
    }

    private function netPromotionExpenseFor(int $orderId): int
    {
        return $this->orderCategorySum($orderId, 'promotion_expense', 'debit')
            - $this->orderCategorySum($orderId, 'promotion_expense', 'credit');
    }

    private function orderCategorySum(int $orderId, string $category, string $direction): int
    {
        $db   = db();
        $row  = $db->query(
            'SELECT COALESCE(SUM(entry.amount_minor), 0) AS total'
            . ' FROM ' . $db->DBPrefix . 'ledger_entries entry'
            . ' INNER JOIN ' . $db->DBPrefix . 'ledger_transactions txn ON txn.id = entry.ledger_transaction_id'
            . ' WHERE txn.order_id = ? AND entry.category = ? AND entry.direction = ?',
            [$orderId, $category, $direction],
        )->getRowArray();

        return (int) ($row['total'] ?? 0);
    }

    /** @return array<string, int|numeric-string> */
    private function anchorFor(int $orderId): array
    {
        $anchor = db()->table('finance_refund_allocations')->where('order_id', $orderId)->get()->getRowArray();

        self::assertNotNull($anchor, 'The allocation anchor exists for order ' . $orderId);

        return $anchor;
    }

    /** @return array<int, int> creator id => applied reversal minor */
    private function appliedPerCreator(int $allocationId): array
    {
        $applied = [];

        foreach (db()->table('finance_refund_allocation_creators')->where('allocation_id', $allocationId)->get()->getResultArray() as $row) {
            $applied[(int) $row['creator_id']] = (int) $row['applied_reversal_minor'];
        }

        return $applied;
    }
}
