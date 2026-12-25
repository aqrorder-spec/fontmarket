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
        return $this->paidSnapshotWithCurrency('USD');
    }

    /**
     * FIN-CP02/F04 seam: the paid snapshot with a controllable order
     * currency (stored values reach the settlement lane verbatim).
     */
    private function paidSnapshotWithCurrency(string $currency): OrderWithItems
    {
        $snapshot = $this->snapshot('paid', [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 3000, 'fee_minor' => 300],
            ['creator_id' => self::CREATOR_B, 'total_minor' => 2000, 'fee_minor' => 200],
        ]);

        return new OrderWithItems(
            $snapshot->id,
            $snapshot->orderNumber,
            array_merge($snapshot->order, ['currency' => $currency]),
            $snapshot->items,
        );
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

    // ----------------------------------------------------------------
    // F-03 (financial P0 wave): the platform-funded coupon subsidy leg
    // ----------------------------------------------------------------

    /**
     * Couponed order snapshot: subtotal 4500, discount 450, captured 4050
     * (the audit's exact scenario), single creator, fee 0 (DEC-010 TBD).
     *
     * @return OrderWithItems
     */
    private function couponedSnapshot(array $overrides = []): OrderWithItems
    {
        return new OrderWithItems(77, 'FM-CouponedOrder00000001', array_merge([
            'id'             => 77,
            'status'         => 'paid',
            'currency'       => 'USD',
            'subtotal_minor' => 4500,
            'discount_minor' => 450,
            'fee_minor'      => 0,
            'total_minor'    => 4050,
            'coupon_snapshot' => ['coupon_id' => 5, 'code' => 'SAVE10', 'funding_source' => 'platform'],
        ], $overrides), [
            ['creator_id' => self::CREATOR_A, 'total_minor' => 4500, 'fee_minor' => 0],
        ]);
    }

    public function testCouponedOrderBooksTheSubsidyLegAndReconcilesToTheCapturedAmount(): void
    {
        $this->orders->setSnapshot($this->couponedSnapshot());

        self::assertSame(1, $this->command->handle(77));

        $creator = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_A, 'USD');
        $platform = $this->ledger->findOrCreatePlatformAccount('USD');

        // The creator basis stays UNDISCOUNTED (ADR-0019: the seller is whole).
        self::assertSame(4500, $this->categorySum(
            $this->ledger->entriesForAccount($creator->id),
            LedgerEntryCategory::GROSS_SALES,
            LedgerEntry::DIRECTION_CREDIT,
        ));

        // The subsidy books EXPLICITLY: platform promotion_expense DEBIT 450.
        self::assertSame(450, $this->categorySum(
            $this->ledger->entriesForAccount($platform->id),
            LedgerEntryCategory::PROMOTION_EXPENSE,
            LedgerEntry::DIRECTION_DEBIT,
        ));

        // The F-03 reconciliation equation (fee=0 posture):
        // creator_payable credits (4500) - promotion_expense debits (450)
        // == the CAPTURED amount (4050) — never the undiscounted 4500.
        $payable = $this->categorySum(
            $this->ledger->entriesForAccount($platform->id),
            LedgerEntryCategory::CREATOR_PAYABLE,
            LedgerEntry::DIRECTION_CREDIT,
        );

        self::assertSame(4050, $payable - 450, 'The ledger reconciles to the actual captured amount.');
        self::assertSame(4050, (int) $this->couponedSnapshot()->order['total_minor']);
    }

    public function testCouponedSettlementIsIdempotentNoDuplicateSubsidyLeg(): void
    {
        $this->orders->setSnapshot($this->couponedSnapshot());

        self::assertSame(1, $this->command->handle(77));
        $entriesAfterFirst = count($this->ledger->entries);

        self::assertSame(0, $this->command->handle(77));
        self::assertCount($entriesAfterFirst, $this->ledger->entries, 'A replayed order.paid settlement appends nothing — including the subsidy leg.');
    }

    public function testUnknownCouponFundingSourceHoldsTheSettlementForReview(): void
    {
        $this->orders->setSnapshot($this->couponedSnapshot([
            'coupon_snapshot' => ['coupon_id' => 5, 'code' => 'MYSTERY', 'funding_source' => 'shared'],
        ]));

        self::assertSame(0, $this->command->handle(77), 'An unsupported funding source never settles.');
        self::assertSame([], $this->ledger->transactions, 'No ledger transaction was booked.');
        self::assertContains('finance.settlement_held_unknown_funding', $this->audit->actions(), 'The hold is an audited, visible exception — never a silent zero discount.');
    }

    public function testLegacyCouponSnapshotWithoutFundingSourceSettlesUnderTheDocumentedPlatformPolicy(): void
    {
        $this->orders->setSnapshot($this->couponedSnapshot([
            'coupon_snapshot' => ['coupon_id' => 5, 'code' => 'LEGACY'],
        ]));

        self::assertSame(1, $this->command->handle(77));

        $platform = $this->ledger->findOrCreatePlatformAccount('USD');

        // ADR-0019's ACCEPTED 'platform' policy governed every couponed
        // order this ledger ever settled — legacy snapshots are DOCUMENTED,
        // not guessed, and the subsidy leg still books.
        self::assertSame(450, $this->categorySum(
            $this->ledger->entriesForAccount($platform->id),
            LedgerEntryCategory::PROMOTION_EXPENSE,
            LedgerEntry::DIRECTION_DEBIT,
        ));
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

    // ----------------------------------------------------------------
    // FIN-CP02/F04: the canonical currency whitelist re-asserted at the
    // settlement lane (fail-closed auditable hold)
    // ----------------------------------------------------------------

    public function testUnsupportedSnapshotCurrencyHoldsTheSettlementFailClosed(): void
    {
        $this->orders->setSnapshot($this->paidSnapshotWithCurrency('EUR'));

        self::assertSame(0, $this->command->handle(77), 'An unsupported stored currency never settles.');
        self::assertSame([], $this->ledger->transactions, 'No ledger transaction was booked.');
        self::assertSame([], $this->ledger->entries, 'No entries — no foreign-currency ledger bucket.');
        self::assertSame([], $this->ledger->accounts, 'No account rows — the guard fires before any account side effect.');
        self::assertContains('finance.settlement_held_currency_invalid', $this->audit->actions(), 'The hold is an auditable outcome (the P2-RR-08 vocabulary mirrored on the settlement lane).');
    }

    public function testLowercaseSupportedCurrencySettlesOnTheCanonicalBucket(): void
    {
        $this->orders->setSnapshot($this->paidSnapshotWithCurrency('usd'));

        self::assertSame(2, $this->command->handle(77), 'A differently-cased supported input settles — canonically.');

        $transaction = reset($this->ledger->transactions);

        self::assertSame('USD', $transaction->currency, 'The canonicalized value is the only value that flows downstream.');
        self::assertNotContains('usd', array_map(
            static fn (\Modules\Finance\Domain\Entities\LedgerAccount $account): string => $account->currency,
            $this->ledger->accounts,
        ), 'No second lowercase account bucket is minted.');
    }

    // ----------------------------------------------------------------
    // FIN-CP02/F05: the audit write joins the booking boundary — a
    // failure PROPAGATES (rollback of the real DB writes is proven on
    // the SQLite integration lane, SettlementBoundaryTest)
    // ----------------------------------------------------------------

    public function testAnAuditWriteFailurePropagatesOutOfTheCommand(): void
    {
        $this->orders->setSnapshot($this->paidSnapshot());

        $command = new \Modules\Finance\Application\Commands\RecordOrderSettlement(
            $this->orders,
            $this->rules,
            $this->ledger,
            $this->ledger,
            new class () implements \Common\Contracts\AuditWriterInterface {
                public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
                {
                    throw new \RuntimeException('audit lane failure (test double)');
                }
            },
            new \Tests\Support\Finance\FixedClock(),
        );

        try {
            $command->handle(77);
            self::fail('The audit failure must propagate (F05: never a settled ledger without its audit trail).');
        } catch (\RuntimeException $expected) {
            self::assertStringContainsString('audit lane failure', $expected->getMessage());
        }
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
