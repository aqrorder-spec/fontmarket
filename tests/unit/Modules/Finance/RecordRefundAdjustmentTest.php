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
use Tests\Support\Finance\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * Refund adjustment recording (FIN-002): per-creator pro-rata refund
 * booked as a SEPARATE ledger transaction (kind refund_adjustment,
 * refund_ref) with mirrored refund entries, idempotent per
 * (refund_ref, kind).
 *
 * @covers FIN-002
 */
final class RecordRefundAdjustmentTest extends TestCase
{
    private const CREATOR_A = 5;
    private const CREATOR_B = 7;

    private InMemoryLedgerRepositories $ledger;
    private FakeOrderSnapshotQuery $orders;
    private SpyAuditWriter $audit;
    private RecordRefundAdjustment $command;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ledger = new InMemoryLedgerRepositories();
        $this->orders = new FakeOrderSnapshotQuery();
        $this->audit  = new SpyAuditWriter();

        $this->command = new RecordRefundAdjustment(
            $this->orders,
            $this->ledger,
            $this->ledger,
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
}
