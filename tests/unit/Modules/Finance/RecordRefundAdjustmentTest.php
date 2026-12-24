<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Modules\Finance\Application\Commands\RecordRefundAdjustment;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Order\Application\DTO\OrderWithItems;
use Tests\Support\Finance\FakeOrderSnapshotQuery;
use Tests\Support\Finance\FixedClock;
use Tests\Support\Finance\InMemoryLedgerRepositories;
use Tests\Support\Finance\InMemoryRefundAllocationRepository;
use Tests\Support\Finance\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * Refund adjustment recording (FIN-002): per-creator pro-rata refund
 * booked as a SEPARATE ledger transaction (kind refund_adjustment,
 * refund_ref) with mirrored refund entries, idempotent per
 * (refund_ref, kind).
 *
 * P1-RF-01 (financial P1 follow-up, 2026-12-24): CUMULATIVE allocation —
 * every event advances the cumulative buyer refund R_c and books only the
 * delta between the new cumulative allocation and the applied state, so
 * reconciliation is exact to the minor unit at EVERY cumulative point:
 *   cumulative_buyer_refund == cumulative_creator_reversal
 *                             - cumulative_promotion_expense_reversal
 * (platform-funded coupon policy, fee=0/tax=0 — the DEC-010 scope; fee>0
 * or tax>0 coupon snapshots FAIL CLOSED into a held, audited outcome).
 *
 * @covers FIN-002 P1-RF-01
 */
final class RecordRefundAdjustmentTest extends TestCase
{
    private const CREATOR_A = 5;
    private const CREATOR_B = 7;

    private InMemoryLedgerRepositories $ledger;
    private InMemoryRefundAllocationRepository $allocations;
    private FakeOrderSnapshotQuery $orders;
    private SpyAuditWriter $audit;
    private RecordRefundAdjustment $command;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ledger     = new InMemoryLedgerRepositories();
        $this->allocations = new InMemoryRefundAllocationRepository();
        $this->orders      = new FakeOrderSnapshotQuery();
        $this->audit      = new SpyAuditWriter();

        $this->command = new RecordRefundAdjustment(
            $this->orders,
            $this->ledger,
            $this->ledger,
            $this->allocations,
            $this->audit,
            new FixedClock(),
        );
    }

    private function paidSnapshot(): OrderWithItems
    {
        return new OrderWithItems(77, 'FM-TestOrder0000000000001', [
            'id'       => 77,
            'status'   => 'paid',
            'currency' => 'USD',
        ], [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 3000, 'fee_minor' => 300],
            ['creator_id' => self::CREATOR_B, 'total_minor' => 2000, 'fee_minor' => 200],
        ]);
    }

    public function testRecordsRefundAsSeparateTransactionPerCreator(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot());

        $adjustedCreators = $this->command->handle('RF-TestRefund0000000001', 77, 1000, 'USD');

        self::assertSame(2, $adjustedCreators);
        self::assertCount(1, $this->ledger->transactions, 'The refund is a SEPARATE transaction, not a settlement edit.');

        $transaction = reset($this->ledger->transactions);

        self::assertSame(LedgerTransactionKind::REFUND_ADJUSTMENT, $transaction->kind);
        self::assertSame('RF-TestRefund0000000001', $transaction->refundRef);
        self::assertSame(77, $transaction->orderId);

        // Pro-rata split: creator A 600 (3/5), creator B 400 (2/5).
        $accountA = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $accountB = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_B, 'USD');

        self::assertSame(600, $this->refundDebit($accountA->id));
        self::assertSame(400, $this->refundDebit($accountB->id));

        // Platform mirror credits the same amounts.
        $platform = $this->ledger->findOrCreatePlatformAccount('USD');
        $platformRefundCredits = 0;

        foreach ($this->ledger->entriesForAccount($platform->id) as $entry) {
            if ($entry->category === LedgerEntryCategory::REFUND && $entry->isCredit()) {
                $platformRefundCredits += $entry->amountMinor;
            }
        }

        self::assertSame(1000, $platformRefundCredits);

        self::assertContains('finance.refund_adjustment_recorded', $this->audit->actions());
    }

    // ----------------------------------------------------------------
    // F-03 (financial P0 wave): couponed refund reversals on the
    // UNDISCOUNTED basis + the proportional subsidy reversal
    // ----------------------------------------------------------------

    /**
     * Couponed paid snapshot: subtotal 4500, discount 450 (platform-funded),
     * captured total 4050, single creator (fee 0 — DEC-010 TBD posture).
     */
    private function couponedSnapshot(): OrderWithItems
    {
        return new OrderWithItems(77, 'FM-CouponedOrder00000001', [
            'id'             => 77,
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 4500,
            'discount_minor' => 450,
            'fee_minor'      => 0,
            'total_minor'    => 4050,
            'coupon_snapshot' => ['coupon_id' => 5, 'code' => 'SAVE10', 'funding_source' => 'platform'],
        ], [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 4500, 'fee_minor' => 0],
        ]);
    }

    public function testFullRefundOfACouponedOrderReversesTheEntirePayableAndSubsidyExactly(): void
    {
        $this->orders->setSnapshot($this->couponedSnapshot());

        // FULL refund: the buyer's entire captured total (4050) returns.
        self::assertSame(1, $this->command->handle('RF-FullCoupon00000001', 77, 4050, 'USD'));

        $creator = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $platform = $this->ledger->findOrCreatePlatformAccount('USD');

        // The creator's ENTIRE payable (the UNDISCOUNTED 4500 basis) is
        // reversed — the seller is never left holding a couponed slice.
        self::assertSame(4500, $this->refundDebit($creator->id));

        // The platform's subsidy is reversed exactly (the promotion
        // expense disappears with the refunded transaction).
        $subsidyReversed = 0;

        foreach ($this->ledger->entriesForAccount($platform->id) as $entry) {
            if ($entry->category === LedgerEntryCategory::PROMOTION_EXPENSE && $entry->isCredit()) {
                $subsidyReversed += $entry->amountMinor;
            }
        }

        self::assertSame(450, $subsidyReversed);

        // The refund equation: creator reversal (4500) - subsidy reversal
        // (450) == the buyer money returned (4050).
        self::assertSame(4050, $this->refundDebit($creator->id) - $subsidyReversed);
    }

    public function testPartialRefundOfACouponedOrderReversesTheProportionalAllocation(): void
    {
        $this->orders->setSnapshot($this->couponedSnapshot());

        // PARTIAL refund: half the captured total (2025).
        self::assertSame(1, $this->command->handle('RF-HalfCoupon00000001', 77, 2025, 'USD'));

        $creator = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $platform = $this->ledger->findOrCreatePlatformAccount('USD');

        // Half the creator's payable (2250) + half the subsidy (225).
        self::assertSame(2250, $this->refundDebit($creator->id));

        $subsidyReversed = 0;

        foreach ($this->ledger->entriesForAccount($platform->id) as $entry) {
            if ($entry->category === LedgerEntryCategory::PROMOTION_EXPENSE && $entry->isCredit()) {
                $subsidyReversed += $entry->amountMinor;
            }
        }

        self::assertSame(225, $subsidyReversed);

        // The refund equation holds for the partial slice too.
        self::assertSame(2025, $this->refundDebit($creator->id) - $subsidyReversed);
    }

    public function testIdempotentPerRefundRefAndKind(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot());

        self::assertSame(2, $this->command->handle('RF-TestRefund0000000001', 77, 1000, 'USD'));
        $entriesAfterFirst = count($this->ledger->entries);

        self::assertSame(0, $this->command->handle('RF-TestRefund0000000001', 77, 1000, 'USD'));
        self::assertCount(1, $this->ledger->transactions);
        self::assertCount($entriesAfterFirst, $this->ledger->entries, 'A replayed refund event appends nothing (invariant 6/9).');
    }

    public function testSkipsUnknownOrders(): void
    {
        $this->orders->setSnapshot(null);

        self::assertSame(0, $this->command->handle('RF-TestRefund0000000001', 77, 1000, 'USD'));
        self::assertSame([], $this->ledger->transactions);
    }

    public function testSkipsIncompletePayload(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot());

        self::assertSame(0, $this->command->handle('', 77, 1000, 'USD'), 'Empty refund_ref drops the event.');
        self::assertSame(0, $this->command->handle('RF-TestRefund0000000001', 0, 1000, 'USD'), 'Missing order_id drops the event.');
        self::assertSame(0, $this->command->handle('RF-TestRefund0000000001', 77, 0, 'USD'), 'Zero amount drops the event.');
        self::assertSame(0, $this->command->handle('RF-TestRefund0000000001', 77, 1000, ''), 'Missing currency drops the event.');
        self::assertSame([], $this->ledger->transactions);
    }

    // ----------------------------------------------------------------
    // P1-RF-01 — cumulative allocation across multiple creators
    // ----------------------------------------------------------------

    /**
     * The P1 audit repro: G=1000, D=100 (platform-funded), T=900,
     * P_A=333, P_B=667, one partial refund R=10.
     *
     * Required: creator reversal 11 (3 + 8), subsidy reversal 1, net
     * buyer refund 10 — the per-event flooring the audit found booked
     * creator reversal 10 and left one minor unit unreconciled.
     */
    private function twoCreatorCouponedSnapshot(): OrderWithItems
    {
        return new OrderWithItems(88, 'FM-TwoCreatorCoupon000001', [
            'id'             => 88,
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 1000,
            'discount_minor' => 100,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 900,
            'coupon_snapshot' => ['coupon_id' => 9, 'code' => 'P1RF01', 'funding_source' => 'platform'],
        ], [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 333, 'fee_minor' => 0],
            ['creator_id' => self::CREATOR_B, 'total_minor' => 667, 'fee_minor' => 0],
        ]);
    }

    public function testTwoCreatorPartialCouponRefundReconcilesToTheExactMinorUnit(): void
    {
        $this->orders->setSnapshot($this->twoCreatorCouponedSnapshot());

        self::assertSame(2, $this->command->handle('RF-P1Rf01Repro00000001', 88, 10, 'USD'));

        $accountA = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $accountB = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_B, 'USD');
        $platform = $this->ledger->findOrCreatePlatformAccount('USD');

        // Cumulative creator-reversal target: R_c(10) + subsidy(1) = 11,
        // allocated {A: floor(11*333/1000)=3, B: remainder 8}.
        self::assertSame(3, $this->refundDebit($accountA->id));
        self::assertSame(8, $this->refundDebit($accountB->id));

        // Subsidy reversal: floor(10*100/900) = 1.
        self::assertSame(1, $this->subsidyCredit($platform->id));

        // THE invariant: creator reversal (11) - subsidy reversal (1) ==
        // buyer cash returned (10). Exact to the minor unit.
        self::assertSame(10, $this->refundDebit($accountA->id) + $this->refundDebit($accountB->id) - $this->subsidyCredit($platform->id));
    }

    public function testManySmallPartialRefundsConvergeToTheFullRefundTotalsExactly(): void
    {
        $this->orders->setSnapshot($this->twoCreatorCouponedSnapshot());

        // 900 refunds of 1 minor unit each: every one is a per-event
        // fraction; the CUMULATIVE totals must still land exactly on the
        // full-refund totals (payables 333/667, subsidy 100).
        for ($i = 1; $i <= 900; $i++) {
            $ref = sprintf('RF-P1Rf01Small%08d', $i);

            self::assertSame(2, $this->command->handle($ref, 88, 1, 'USD'), 'refund #' . $i . ' adjusted both creators');
        }

        $accountA = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $accountB = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_B, 'USD');
        $platform = $this->ledger->findOrCreatePlatformAccount('USD');

        self::assertSame(333, $this->refundDebit($accountA->id), 'Creator A converges to the entire payable.');
        self::assertSame(667, $this->refundDebit($accountB->id), 'Creator B converges to the entire payable.');
        self::assertSame(100, $this->subsidyCredit($platform->id), 'The subsidy converges to the entire discount.');
        self::assertCount(900, $this->ledger->transactions, 'One ledger transaction per refund operation.');

        // The invariant holds at the cumulative boundary.
        self::assertSame(900, 333 + 667 - 100);
    }

    public function testDifferentPartitionsOfTheSameTotalRefundConvergeIdentically(): void
    {
        // Partition X: 10 + 20 + 870.
        $ledgerX     = $this->partitionRun([10, 20, 870]);
        // Partition Y: 450 + 450.
        $ledgerY     = $this->partitionRun([450, 450]);
        // Partition Z: one aggregated 900.
        $ledgerZ     = $this->partitionRun([900]);

        foreach ([$ledgerX, $ledgerY] as $ledger) {
            self::assertSame($ledgerZ, $ledger, 'Any partition converges to the aggregated refund totals.');
        }
    }

    /**
     * @param list<int> $amounts
     *
     * @return array<string, int>
     */
    private function partitionRun(array $amounts): array
    {
        $ledger       = new InMemoryLedgerRepositories();
        $allocations  = new InMemoryRefundAllocationRepository();
        $orders       = new FakeOrderSnapshotQuery();
        $orders->setSnapshot($this->twoCreatorCouponedSnapshot());

        $command = new RecordRefundAdjustment(
            $orders,
            $ledger,
            $ledger,
            $allocations,
            new SpyAuditWriter(),
            new FixedClock(),
        );

        foreach ($amounts as $index => $amount) {
            $command->handle(sprintf('RF-P1Rf01Part%06d', $index + 1), 88, $amount, 'USD');
        }

        $accountA = $ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $accountB = $ledger->findOrCreateCreatorAccount(self::CREATOR_B, 'USD');
        $platform = $ledger->findOrCreatePlatformAccount('USD');

        return [
            'creatorA' => $this->refundDebit($accountA->id),
            'creatorB' => $this->refundDebit($accountB->id),
            'subsidy'  => $this->subsidyCredit($platform->id),
            'buyer'    => array_sum($amounts),
        ];
    }

    public function testFullRefundAfterPartialRefundsBooksOnlyTheRemainingDeltas(): void
    {
        $this->orders->setSnapshot($this->twoCreatorCouponedSnapshot());

        // A partial 400 first: cumulative target floor(400+44)... the
        // first event's cumulative allocation: R_c=400, subsidy 44,
        // creator target 444 -> A floor(444*333/1000)=147, B 297.
        $this->command->handle('RF-P1Rf01Partial000001', 88, 400, 'USD');

        $accountA = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $accountB = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_B, 'USD');
        $platform = $this->ledger->findOrCreatePlatformAccount('USD');

        self::assertSame(147, $this->refundDebit($accountA->id), 'The partial event books only its cumulative delta slice.');
        self::assertSame(297, $this->refundDebit($accountB->id));
        self::assertSame(44, $this->subsidyCredit($platform->id));

        // The full 900 now (R_c 400 -> 900): only the REMAINING deltas.
        $this->command->handle('RF-P1Rf01Full000000001', 88, 500, 'USD');

        self::assertSame(333, $this->refundDebit($accountA->id), 'A lands on the entire payable, not more.');
        self::assertSame(667, $this->refundDebit($accountB->id), 'B lands on the entire payable, not more.');
        self::assertSame(100, $this->subsidyCredit($platform->id), 'The subsidy lands on the entire discount, not more.');
        // The invariant holds at the final cumulative point.
        self::assertSame(900, 333 + 667 - 100);
    }

    public function testAllocationIsDeterministicWhenItemRowsArriveInDifferentOrder(): void
    {
        $reversedItems = new OrderWithItems(88, 'FM-TwoCreatorCoupon000001', [
            'id'             => 88,
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 1000,
            'discount_minor' => 100,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 900,
            'coupon_snapshot' => ['coupon_id' => 9, 'code' => 'P1RF01', 'funding_source' => 'platform'],
        ], [
            ['creator_id' => self::CREATOR_B, 'total_minor' => 667, 'fee_minor' => 0],
            ['creator_id' => self::CREATOR_A, 'total_minor' => 333, 'fee_minor' => 0],
        ]);

        $this->orders->setSnapshot($reversedItems);

        $this->command->handle('RF-P1Rf01Order00000001', 88, 10, 'USD');

        $accountA = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $accountB = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_B, 'USD');

        // Identical allocation to the forward-order snapshot: the rule
        // sorts ascending creator_id, never consulting row order.
        self::assertSame(3, $this->refundDebit($accountA->id));
        self::assertSame(8, $this->refundDebit($accountB->id));
    }

    public function testThreeCreatorsWithUnevenSharesAllocateExactly(): void
    {
        $snapshot = new OrderWithItems(99, 'FM-ThreeCreatorCoupon0001', [
            'id'             => 99,
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 1000,
            'discount_minor' => 100,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 900,
            'coupon_snapshot' => ['coupon_id' => 11, 'code' => 'P1RF01B', 'funding_source' => 'platform'],
        ], [
            ['creator_id' => 11, 'total_minor' => 101, 'fee_minor' => 0],
            ['creator_id' => 22, 'total_minor' => 333, 'fee_minor' => 0],
            ['creator_id' => 33, 'total_minor' => 566, 'fee_minor' => 0],
        ]);

        $this->orders->setSnapshot($snapshot);

        // R = 7: subsidy floor(7*100/900) = 0; creator target 7 over
        // basis {101, 333, 566}/1000 ascending: floor(7*101/1000)=0,
        // floor(7*333/1000)=2, final 33 gets 7-0-2=5.
        $this->command->handle('RF-P1Rf01Three000001', 99, 7, 'USD');

        self::assertSame(0, $this->refundDebit($this->ledger->findOrCreateCreatorAccount(11, 'USD')->id));
        self::assertSame(2, $this->refundDebit($this->ledger->findOrCreateCreatorAccount(22, 'USD')->id));
        self::assertSame(5, $this->refundDebit($this->ledger->findOrCreateCreatorAccount(33, 'USD')->id));

        // A refund with a fractional remainder on all three legs: R = 999
        // is over the cap — use R=899 (T-1): subsidy floor(899*100/900)=99;
        // creator target 998 over the same basis: floor(998*101/1000)=100,
        // floor(998*333/1000)=332, final gets 998-100-332=566.
        $this->command->handle('RF-P1Rf01Three000002', 99, 892, 'USD');

        self::assertSame(100, $this->refundDebit($this->ledger->findOrCreateCreatorAccount(11, 'USD')->id));
        self::assertSame(332, $this->refundDebit($this->ledger->findOrCreateCreatorAccount(22, 'USD')->id));
        self::assertSame(566, $this->refundDebit($this->ledger->findOrCreateCreatorAccount(33, 'USD')->id));
        self::assertSame(99, $this->subsidyCredit($this->ledger->findOrCreatePlatformAccount('USD')->id));

        // Invariant: 998 - 99 == 899 == the cumulative buyer refund (7+892).
        self::assertSame(899, 100 + 332 + 566 - 99);
    }

    // ----------------------------------------------------------------
    // P1-RF-01 — fail-closed scope (DEC-010 boundary)
    // ----------------------------------------------------------------

    public function testCouponSnapshotWithNonZeroFeesFailsClosed(): void
    {
        $feeSnapshot = new OrderWithItems(88, 'FM-TwoCreatorCoupon000001', [
            'id'             => 88,
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 1000,
            'discount_minor' => 100,
            'fee_minor'      => 40,
            'tax_minor'      => 0,
            'total_minor'    => 900,
            'coupon_snapshot' => ['coupon_id' => 9, 'code' => 'P1RF01', 'funding_source' => 'platform'],
        ], [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 500, 'fee_minor' => 40],
            ['creator_id' => self::CREATOR_B, 'total_minor' => 500, 'fee_minor' => 0],
        ]);

        $this->orders->setSnapshot($feeSnapshot);

        self::assertSame(0, $this->command->handle('RF-P1Rf01Fee000000001', 88, 10, 'USD'));
        self::assertSame([], $this->ledger->transactions, 'No ledger movement for an unsupported fee posture.');
        self::assertContains('finance.refund_adjustment_held_unsupported_fee', $this->audit->actions());
    }

    public function testCouponSnapshotWithNonZeroTaxFailsClosed(): void
    {
        $taxSnapshot = new OrderWithItems(88, 'FM-TwoCreatorCoupon000001', [
            'id'             => 88,
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 1000,
            'discount_minor' => 100,
            'fee_minor'      => 0,
            'tax_minor'      => 30,
            'total_minor'    => 900,
            'coupon_snapshot' => ['coupon_id' => 9, 'code' => 'P1RF01', 'funding_source' => 'platform'],
        ], [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 333, 'fee_minor' => 0],
            ['creator_id' => self::CREATOR_B, 'total_minor' => 667, 'fee_minor' => 0],
        ]);

        $this->orders->setSnapshot($taxSnapshot);

        self::assertSame(0, $this->command->handle('RF-P1Rf01Tax000000001', 88, 10, 'USD'));
        self::assertSame([], $this->ledger->transactions, 'No ledger movement for an unsupported tax posture.');
        self::assertContains('finance.refund_adjustment_held_unsupported_fee', $this->audit->actions());
    }

    public function testCumulativeRefundAboveTheCapturedTotalIsHeld(): void
    {
        $this->orders->setSnapshot($this->twoCreatorCouponedSnapshot());

        // 890 then a 20 refund would exceed the captured 900 (890 + 20 > 900).
        $this->command->handle('RF-P1Rf01Cap000000001', 88, 890, 'USD');

        self::assertSame(0, $this->command->handle('RF-P1Rf01Cap000000002', 88, 20, 'USD'));
        self::assertCount(1, $this->ledger->transactions, 'The over-cap event books nothing.');
        self::assertContains('finance.refund_adjustment_held_over_cap', $this->audit->actions());
    }

    public function testAnchorDriftOnTheSnapshotTotalsIsHeld(): void
    {
        $this->orders->setSnapshot($this->twoCreatorCouponedSnapshot());

        // A first refund creates the anchor at T=900/D=100...
        $this->command->handle('RF-P1Rf01Drift0000001', 88, 10, 'USD');

        // ...then the snapshot reports DIFFERENT totals (drift/corruption).
        $drifted = new OrderWithItems(88, 'FM-TwoCreatorCoupon000001', [
            'id'             => 88,
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 1000,
            'discount_minor' => 100,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 950, // drifted captured total
            'coupon_snapshot' => ['coupon_id' => 9, 'code' => 'P1RF01', 'funding_source' => 'platform'],
        ], [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 333, 'fee_minor' => 0],
            ['creator_id' => self::CREATOR_B, 'total_minor' => 667, 'fee_minor' => 0],
        ]);
        $this->orders->setSnapshot($drifted);

        self::assertSame(0, $this->command->handle('RF-P1Rf01Drift0000002', 88, 10, 'USD'));
        self::assertCount(1, $this->ledger->transactions, 'Drifted state books nothing new.');
        self::assertContains('finance.refund_adjustment_held_anchor_drift', $this->audit->actions());
    }

    public function testDuplicateReplayAfterOtherRefundsAddsNothing(): void
    {
        $this->orders->setSnapshot($this->twoCreatorCouponedSnapshot());

        $this->command->handle('RF-P1Rf01Dup000000001', 88, 10, 'USD');
        $this->command->handle('RF-P1Rf01Dup000000002', 88, 20, 'USD');
        $entriesAfterTwo = count($this->ledger->entries);

        // A replay of the FIRST refund_ref (redelivery) must not re-apply
        // its amount — idempotency is per refund_ref.
        self::assertSame(0, $this->command->handle('RF-P1Rf01Dup000000001', 88, 10, 'USD'));
        self::assertCount(2, $this->ledger->transactions);
        self::assertCount($entriesAfterTwo, $this->ledger->entries);
    }

    private function refundDebit(int $accountId): int
    {
        $sum = 0;

        foreach ($this->ledger->entriesForAccount($accountId) as $entry) {
            if ($entry->category === LedgerEntryCategory::REFUND && ! $entry->isCredit()) {
                $sum += $entry->amountMinor;
            }
        }

        return $sum;
    }

    private function subsidyCredit(int $accountId): int
    {
        $sum = 0;

        foreach ($this->ledger->entriesForAccount($accountId) as $entry) {
            if ($entry->category === LedgerEntryCategory::PROMOTION_EXPENSE && $entry->isCredit()) {
                $sum += $entry->amountMinor;
            }
        }

        return $sum;
    }

    // ----------------------------------------------------------------
    // P1-RF-02 follow-up (WP-6): the fail-closed currency guard
    // ----------------------------------------------------------------

    public function testARefundEventOfAMismatchedSnapshotCurrencyIsHeld(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot()); // USD snapshot

        // An IDR event against a USD order: fail-closed HELD — no ledger
        // entry, no anchor creation, no allocation state advance.
        self::assertSame(0, $this->command->handle('RF-P1Rf02Cur00000001', 77, 1000, 'IDR'));

        self::assertSame([], $this->ledger->transactions, 'A currency-mismatched event books nothing.');
        self::assertContains('finance.refund_adjustment_held_currency_mismatch', $this->audit->actions());

        // The anchor was NEVER created for the mismatched currency.
        $anchor = $this->allocations->lockForOrder(77);
        self::assertNull($anchor, 'No allocation anchor exists for a mismatched-currency event.');
    }

    public function testARefundEventOfAMismatchedAnchorCurrencyIsHeldOnReplay(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot());

        // The FIRST event creates the USD anchor.
        self::assertSame(2, $this->command->handle('RF-P1Rf02Anc00000001', 77, 1000, 'USD'));

        // A SECOND event of a different VALID currency never advances
        // another currency's anchor (the replay edge of the currency
        // guard). P2-RR-08: IDR (canonical, supported) — an unsupported
        // code would hold as currency_invalid before comparison.
        self::assertSame(0, $this->command->handle('RF-P1Rf02Anc00000002', 77, 500, 'IDR'));

        self::assertContains('finance.refund_adjustment_held_currency_mismatch', $this->audit->actions());
        self::assertCount(1, $this->ledger->transactions, 'Still exactly ONE booked adjustment — the USD one.');

        // The anchor's cumulative state was NOT advanced by the IDR event.
        $anchor = $this->allocations->lockForOrder(77);
        self::assertSame(1000, $anchor->cumulativeBuyerRefundMinor, 'The anchor advanced only by its own currency\'s events.');
    }

    // ----------------------------------------------------------------
    // P2-RR-08 — canonical currency validation BEFORE the allocation
    // anchor: the missing / invalid / whitespace fail-closed edges
    // (the old first guard's `!== ''` bypass closed)
    // ----------------------------------------------------------------

    /** @param array<string, mixed> $order */
    private function snapshotWithOrder(array $order): void
    {
        $this->orders->setSnapshot(new OrderWithItems(77, 'FM-P2RR08Snap00000001', $order, [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 3000, 'fee_minor' => 300],
            ['creator_id' => self::CREATOR_B, 'total_minor' => 2000, 'fee_minor' => 200],
        ]));
    }

    public function testASnapshotWithoutACurrencyKeyIsHeldNotBooked(): void
    {
        // The RR-08 repro: the snapshot's currency key MISSING — the old
        // first guard's `!== ''` bypassed and the anchor path ran with an
        // untrusted currency; now the outcome is an auditable HELD.
        $this->snapshotWithOrder(['id' => 77, 'status' => 'paid']);

        self::assertSame(0, $this->command->handle('RF-P2RR08Miss000001', 77, 1000, 'USD'));

        self::assertContains('finance.refund_adjustment_held_currency_missing', $this->audit->actions());
        self::assertSame([], $this->ledger->transactions, 'No ledger transaction — the untrusted currency never reaches the anchor path.');
        self::assertNull($this->allocations->lockForOrder(77), 'No allocation anchor was created for a currency-less snapshot.');
    }

    public function testASnapshotWithANullCurrencyIsHeldNotBooked(): void
    {
        $this->snapshotWithOrder(['id' => 77, 'status' => 'paid', 'currency' => null]);

        self::assertSame(0, $this->command->handle('RF-P2RR08Null0000001', 77, 1000, 'USD'));

        self::assertContains('finance.refund_adjustment_held_currency_missing', $this->audit->actions());
        self::assertSame([], $this->ledger->transactions);
        self::assertNull($this->allocations->lockForOrder(77));
    }

    public function testASnapshotWithAnEmptyOrWhitespaceCurrencyIsHeldNotBooked(): void
    {
        $this->snapshotWithOrder(['id' => 77, 'status' => 'paid', 'currency' => '']);
        self::assertSame(0, $this->command->handle('RF-P2RR08Empty0000001', 77, 1000, 'USD'));

        $this->snapshotWithOrder(['id' => 77, 'status' => 'paid', 'currency' => '   ']);
        self::assertSame(0, $this->command->handle('RF-P2RR08Wsp0000001', 77, 1000, 'USD'));

        $held = array_values(array_filter($this->audit->actions(), static fn (string $a): bool => $a === 'finance.refund_adjustment_held_currency_missing'));

        self::assertCount(2, $held, 'Each whitespace-only snapshot currency is an auditable held event.');
        self::assertSame([], $this->ledger->transactions);
        self::assertNull($this->allocations->lockForOrder(77));
    }

    public function testAnEmptyOrWhitespaceEventCurrencyIsAnAuditableHeldOutcome(): void
    {
        // P2-RR-08: the empty event currency is no longer the silent
        // payload skip — with an order id + refund reference available the
        // outcome is an auditable HELD event (currency_missing).
        $this->orders->setSnapshot($this->paidSnapshot());

        self::assertSame(0, $this->command->handle('RF-P2RR08EvtEmpty001', 77, 1000, ''));
        self::assertSame(0, $this->command->handle('RF-P2RR08EvtWsp0001', 77, 1000, '   '));

        $held = array_values(array_filter($this->audit->actions(), static fn (string $a): bool => $a === 'finance.refund_adjustment_held_currency_missing'));

        self::assertCount(2, $held, 'The empty/whitespace event currency holds with a durable audit signal — never a silent drop.');
        self::assertSame([], $this->ledger->transactions);
        self::assertNull($this->allocations->lockForOrder(77), 'No anchor from an event whose currency is missing.');
    }

    public function testAMalformedOrUnsupportedEventCurrencyIsHeldNotBooked(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot()); // USD snapshot

        foreach (['RF-P2RR08Inv10000001', 'RF-P2RR08Inv10000002', 'RF-P2RR08Inv10000003'] as $i => $eventRef) {
            $currency = ['EURO', 'US', 'XYZ'][$i];

            self::assertSame(0, $this->command->handle($eventRef, 77, 1000, $currency), sprintf('The %s event currency is held.', $currency));
        }

        $held = array_values(array_filter($this->audit->actions(), static fn (string $a): bool => $a === 'finance.refund_adjustment_held_currency_invalid'));

        self::assertCount(3, $held, 'Malformed (EURO/US) and unsupported-but-shaped (XYZ) codes hold as currency_invalid.');
        self::assertSame([], $this->ledger->transactions);
        self::assertNull($this->allocations->lockForOrder(77));
    }

    public function testAMalformedOrUnsupportedSnapshotCurrencyIsHeldNotBooked(): void
    {
        $this->snapshotWithOrder(['id' => 77, 'status' => 'paid', 'currency' => 'EURO']);

        self::assertSame(0, $this->command->handle('RF-P2RR08SnapInv001', 77, 1000, 'USD'));

        self::assertContains('finance.refund_adjustment_held_currency_invalid', $this->audit->actions());
        self::assertSame([], $this->ledger->transactions);
        self::assertNull($this->allocations->lockForOrder(77));
    }

    public function testALowercaseButSupportedEventCurrencyCanonicalizesAndBooksWithTheCanonicalValue(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot()); // USD snapshot

        self::assertSame(2, $this->command->handle('RF-P2RR08Canon0000001', 77, 1000, 'usd'));

        // The CANONICAL value flows downstream — anchor, transaction, audit.
        $anchor = $this->allocations->lockForOrder(77);

        self::assertNotNull($anchor);
        self::assertSame('USD', $anchor->currency, 'The anchor carries the canonical currency, never the raw event casing.');

        $transaction = \reset($this->ledger->transactions) ?: null;

        self::assertNotNull($transaction);
        self::assertSame('USD', $transaction->currency, 'The ledger transaction carries the canonical currency.');

        foreach ($this->audit->records as $record) {
            if ($record['action'] === 'finance.refund_adjustment_recorded') {
                self::assertSame('USD', $record['context']['currency'], 'The audit context carries the canonical currency.');
            }
        }
    }

    public function testAHeldInvalidCurrencyEventMutatesNothingOnRedelivery(): void
    {
        $this->snapshotWithOrder(['id' => 77, 'status' => 'paid']);

        // Redelivery of the SAME invalid event: still held, and the
        // invalid event never poisons the allocation state on a later
        // replay — a subsequent VALID event books its own correct single
        // allocation with the canonical currency.
        self::assertSame(0, $this->command->handle('RF-P2RR08Redeliver1', 77, 1000, 'USD'));
        self::assertSame(0, $this->command->handle('RF-P2RR08Redeliver1', 77, 1000, 'USD'));

        self::assertNull($this->allocations->lockForOrder(77), 'The held redelivery never created an anchor.');

        $this->orders->setSnapshot($this->paidSnapshot());

        self::assertSame(2, $this->command->handle('RF-P2RR08Redeliver2', 77, 1000, 'USD'), 'A valid event after the held redelivery still books.');

        $anchor = $this->allocations->lockForOrder(77);

        self::assertSame('USD', $anchor->currency);
        self::assertSame(1000, $anchor->cumulativeBuyerRefundMinor, 'Exactly one valid allocation — the invalid redeliveries consumed no capacity.');
    }
}
