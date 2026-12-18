<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Modules\Finance\Application\Commands\RecordOrderSettlement;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Order\Application\DTO\OrderWithItems;
use Tests\Support\Finance\FakeOrderSnapshotQuery;
use Tests\Support\Finance\FixedClock;
use Tests\Support\Finance\InMemoryCommissionRuleRepository;
use Tests\Support\Finance\InMemoryLedgerRepositories;
use Tests\Support\Finance\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * Order settlement recording (FIN-001/002): per-creator double-entry
 * booking from the Order snapshot, idempotency per (order, kind), and the
 * commission config snapshot columns (rate + version at transaction time).
 *
 * @covers FIN-001 FIN-002
 */
final class RecordOrderSettlementTest extends TestCase
{
    private const CREATOR_A = 5;
    private const CREATOR_B = 7;

    private InMemoryLedgerRepositories $ledger;
    private InMemoryCommissionRuleRepository $rules;
    private FakeOrderSnapshotQuery $orders;
    private SpyAuditWriter $audit;
    private RecordOrderSettlement $command;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ledger = new InMemoryLedgerRepositories();
        $this->rules   = new InMemoryCommissionRuleRepository();
        $this->orders = new FakeOrderSnapshotQuery();
        $this->audit  = new SpyAuditWriter();

        $this->command = new RecordOrderSettlement(
            $this->orders,
            $this->rules,
            $this->ledger,
            $this->ledger,
            $this->audit,
            new FixedClock(),
        );
    }

    /**
     * @param list<array{creator_id: int, total_minor: int, fee_minor: int}> $items
     */
    private function snapshot(string $status = 'paid', array $items = []): OrderWithItems
    {
        return new OrderWithItems(77, 'FM-TestOrder0000000000001', [
            'id'       => 77,
            'status'   => $status,
            'currency' => 'USD',
        ], $items);
    }

    private function paidSnapshot(): OrderWithItems
    {
        return $this->snapshot('paid', [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 3000, 'fee_minor' => 300],
            ['creator_id' => self::CREATOR_B, 'total_minor' => 2000, 'fee_minor' => 200],
        ]);
    }

    public function testRecordsPerCreatorEntriesInOneTransaction(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot());

        $settledCreators = $this->command->handle(77);

        self::assertSame(2, $settledCreators, 'Both distinct item creators are settled.');
        self::assertCount(1, $this->ledger->transactions, 'Exactly ONE ledger transaction row per settlement.');

        $transaction = reset($this->ledger->transactions);

        self::assertSame(LedgerTransactionKind::ORDER_SETTLEMENT, $transaction->kind);
        self::assertSame(77, $transaction->orderId);
        self::assertSame('USD', $transaction->currency);

        // Creator A: credit gross_sales 3000, debit platform_fee 300.
        $accountA = $this->creatorAccount(self::CREATOR_A);
        $entriesA = $this->ledger->entriesForAccount($accountA->id);

        self::assertCount(2, $entriesA);
        self::assertSame(3000, $this->categorySum($entriesA, LedgerEntryCategory::GROSS_SALES, LedgerEntry::DIRECTION_CREDIT));
        self::assertSame(300, $this->categorySum($entriesA, LedgerEntryCategory::PLATFORM_FEE, LedgerEntry::DIRECTION_DEBIT));

        // Creator B: credit gross_sales 2000, debit platform_fee 200.
        $accountB = $this->creatorAccount(self::CREATOR_B);
        $entriesB = $this->ledger->entriesForAccount($accountB->id);

        self::assertSame(2000, $this->categorySum($entriesB, LedgerEntryCategory::GROSS_SALES, LedgerEntry::DIRECTION_CREDIT));
        self::assertSame(200, $this->categorySum($entriesB, LedgerEntryCategory::PLATFORM_FEE, LedgerEntry::DIRECTION_DEBIT));

        // Platform mirror: gross debit, fee credit, payable credit (per creator).
        $platform = $this->ledger->findOrCreatePlatformAccount('USD');
        $platformEntries = $this->ledger->entriesForAccount($platform->id);

        self::assertCount(6, $platformEntries, 'Two creator mirrors x three platform entries each.');
        self::assertSame(5000, $this->categorySum($platformEntries, LedgerEntryCategory::GROSS_SALES, LedgerEntry::DIRECTION_DEBIT));
        self::assertSame(500, $this->categorySum($platformEntries, LedgerEntryCategory::PLATFORM_FEE, LedgerEntry::DIRECTION_CREDIT));
        self::assertSame(4500, $this->categorySum($platformEntries, LedgerEntryCategory::CREATOR_PAYABLE, LedgerEntry::DIRECTION_CREDIT));

        self::assertContains('finance.order_settlement_recorded', $this->audit->actions(), 'Settlement is audited.');
    }

    public function testIdempotentPerOrderAndKind(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot());

        self::assertSame(2, $this->command->handle(77));
        $entriesAfterFirst = count($this->ledger->entries);

        self::assertSame(0, $this->command->handle(77), 'A replayed order.paid settlement is a no-op.');
        self::assertCount(1, $this->ledger->transactions, 'Still exactly one settlement transaction.');
        self::assertCount($entriesAfterFirst, $this->ledger->entries, 'No duplicate entries (invariant 6/9).');
    }

    public function testSkipsNonPaidOrders(): void
    {
        $this->orders->setSnapshot($this->snapshot('pending_payment', [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 3000, 'fee_minor' => 300],
        ]));

        self::assertSame(0, $this->command->handle(77));
        self::assertSame([], $this->ledger->transactions);
    }

    public function testSkipsUnknownOrders(): void
    {
        $this->orders->setSnapshot(null);

        self::assertSame(0, $this->command->handle(77));
        self::assertSame([], $this->ledger->transactions);
    }

    public function testSnapshotsActiveRuleRateAndVersion(): void
    {
        $this->rules->insert(new \Modules\Finance\Domain\Entities\CommissionRule(
            0,
            'MVP commission',
            500,
            'USD',
            true,
            3,
            null,
            null,
        ));

        $this->orders->setSnapshot($this->paidSnapshot());

        $this->command->handle(77);

        $transaction = reset($this->ledger->transactions);

        self::assertSame(
            ['default' => false, 'rule_id' => 1, 'rate_bps' => 500, 'version' => 3],
            $transaction->commissionConfigSnapshot,
            'FIN-001: the active rule rate + config version are snapshotted at transaction time.',
        );
    }

    public function testSnapshotsDefaultZeroBpsWhenNoRuleExists(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot());

        $this->command->handle(77);

        $transaction = reset($this->ledger->transactions);

        self::assertSame(
            ['default' => true, 'rule_id' => 0, 'rate_bps' => 0, 'version' => 0],
            $transaction->commissionConfigSnapshot,
            'DEC-010: empty commission_rules snapshot the 0 bps code default.',
        );
    }

    /**
     * Fee basis is the committed ITEM-level fee_minor (FIN-001 snapshot).
     */
    public function testFeeSnapshotUsesItemLevelFeeColumns(): void
    {
        $this->orders->setSnapshot($this->snapshot('paid', [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 3000, 'fee_minor' => 300],
        ]));

        $this->command->handle(77);

        $accountA = $this->creatorAccount(self::CREATOR_A);
        $entriesA = $this->ledger->entriesForAccount($accountA->id);

        self::assertSame(300, $this->categorySum($entriesA, LedgerEntryCategory::PLATFORM_FEE, LedgerEntry::DIRECTION_DEBIT), 'The item-level fee_minor is booked as the platform_fee debit.');
    }

    // ------------------------------------------------------------------

    private function creatorAccount(int $creatorId): \Modules\Finance\Domain\Entities\LedgerAccount
    {
        return $this->ledger->findOrCreateCreatorAccount($creatorId, 'USD');
    }

    /**
     * @param list<LedgerEntry> $entries
     */
    private function categorySum(array $entries, string $category, string $direction): int
    {
        $sum = 0;

        foreach ($entries as $entry) {
            if ($entry->category === $category && $entry->direction === $direction) {
                $sum += $entry->amountMinor;
            }
        }

        return $sum;
    }
}
