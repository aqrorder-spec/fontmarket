<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Modules\Finance\Application\Queries\PayableQuery;
use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerEntryRepository;
use Modules\Finance\Infrastructure\Repositories\DatabaseLedgerTransactionRepository;
use Tests\Support\Finance\InMemoryLedgerRepositories;
use Tests\Support\TestCase;

/**
 * Payable computation (FIN-004; invariant 10): payable = credits - debits
 * over the creator's ledger accounts
 * (= gross - fee - refunds - adjustments - previous payouts), per currency.
 * Also pins the append-only contract: the ledger repositories expose NO
 * update/delete methods (invariant 9).
 *
 * @covers FIN-004
 */
final class PayableComputationTest extends TestCase
{
    private const CREATOR_ID = 5;

    private InMemoryLedgerRepositories $ledger;
    private PayableQuery $payableQuery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ledger      = new InMemoryLedgerRepositories();
        $this->payableQuery = new PayableQuery($this->ledger);
    }

    private function entry(string $category, string $direction, int $amount, string $currency = 'USD'): void
    {
        $account = $this->ledger->findOrCreateCreatorAccount(self::CREATOR_ID, $currency);

        $this->ledger->insertMany([
            LedgerEntry::new($account->id, $direction, $category, $amount, $currency),
        ]);
    }

    public function testPayableIsGrossMinusFeeRefundsAdjustmentsAndPayouts(): void
    {
        // gross 10000, fee 1000 → 9000.
        $this->entry(LedgerEntryCategory::GROSS_SALES, LedgerEntry::DIRECTION_CREDIT, 10000);
        $this->entry(LedgerEntryCategory::PLATFORM_FEE, LedgerEntry::DIRECTION_DEBIT, 1000);

        self::assertSame(9000, $this->payableQuery->payableForCreator(self::CREATOR_ID, 'USD'));

        // refund 500 → 8500.
        $this->entry(LedgerEntryCategory::REFUND, LedgerEntry::DIRECTION_DEBIT, 500);

        self::assertSame(8500, $this->payableQuery->payableForCreator(self::CREATOR_ID, 'USD'));

        // adjustment 300 → 8200.
        $this->entry(LedgerEntryCategory::ADJUSTMENT, LedgerEntry::DIRECTION_DEBIT, 300);

        self::assertSame(8200, $this->payableQuery->payableForCreator(self::CREATOR_ID, 'USD'));

        // previous payout 2000 → 6200 (invariant 10: payouts consume payable).
        $this->entry(LedgerEntryCategory::PAYOUT, LedgerEntry::DIRECTION_DEBIT, 2000);

        self::assertSame(6200, $this->payableQuery->payableForCreator(self::CREATOR_ID, 'USD'));
    }

    public function testPayableIsCurrencyScoped(): void
    {
        $this->entry(LedgerEntryCategory::GROSS_SALES, LedgerEntry::DIRECTION_CREDIT, 10000, 'USD');
        $this->entry(LedgerEntryCategory::GROSS_SALES, LedgerEntry::DIRECTION_CREDIT, 7000, 'EUR');

        self::assertSame(10000, $this->payableQuery->payableForCreator(self::CREATOR_ID, 'USD'));
        self::assertSame(7000, $this->payableQuery->payableForCreator(self::CREATOR_ID, 'EUR'));
        self::assertSame(0, $this->payableQuery->payableForCreator(self::CREATOR_ID, 'GBP'), 'Untraded currencies have zero payable.');
    }

    public function testPayableNeverGoesNegativeForTheCaller(): void
    {
        // Over-refunded creator: debits exceed credits; the query clamps at 0
        // so RequestPayout sees a payable of 0 rather than a negative credit.
        $this->entry(LedgerEntryCategory::GROSS_SALES, LedgerEntry::DIRECTION_CREDIT, 1000);
        $this->entry(LedgerEntryCategory::REFUND, LedgerEntry::DIRECTION_DEBIT, 4000);

        self::assertSame(0, $this->payableQuery->payableForCreator(self::CREATOR_ID, 'USD'));
    }

    /**
     * Invariant 9: the ledger repositories expose NO update/delete methods —
     * append-only by interface design (asserted against the production
     * database repositories, not just the fake).
     */
    public function testLedgerRepositoriesExposeNoUpdateOrDeleteMethods(): void
    {
        $ledgerClasses = [
            DatabaseLedgerEntryRepository::class,
            DatabaseLedgerTransactionRepository::class,
            \Modules\Finance\Infrastructure\Repositories\DatabaseLedgerAccountRepository::class,
            InMemoryLedgerRepositories::class,
        ];

        foreach ($ledgerClasses as $class) {
            foreach (['update', 'delete', 'deleteById', 'updateEntry', 'updateTransaction'] as $forbidden) {
                self::assertFalse(
                    method_exists($class, $forbidden),
                    sprintf('%s must not expose %s() — the ledger is append-only (invariant 9).', $class, $forbidden),
                );
            }
        }
    }

    public function testCreatorPeriodTotalsAggregateByCurrency(): void
    {
        $this->entry(LedgerEntryCategory::GROSS_SALES, LedgerEntry::DIRECTION_CREDIT, 10000);
        $this->entry(LedgerEntryCategory::PLATFORM_FEE, LedgerEntry::DIRECTION_DEBIT, 1000);
        $this->entry(LedgerEntryCategory::REFUND, LedgerEntry::DIRECTION_DEBIT, 500);

        $totals = $this->ledger->totalsForCreatorPeriod(self::CREATOR_ID, '2026-12-01 00:00:00', '2026-12-31 23:59:59');

        self::assertCount(1, $totals);
        self::assertSame('USD', $totals[0]['currency']);
        self::assertSame(10000, $totals[0]['gross_minor']);
        self::assertSame(1000, $totals[0]['fee_minor']);
        self::assertSame(500, $totals[0]['refund_minor']);
        self::assertSame(0, $totals[0]['payout_minor']);
    }
}
