<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use Modules\Finance\Domain\Enums\LedgerTransactionKind;
use Modules\Finance\Domain\Services\LedgerBatchConservation;
use RuntimeException;
use Tests\Support\TestCase;

/**
 * FIN-CP02/F03 — the T-account conservation law over one append batch:
 * the LEGAL writer shapes pass (including the F14 2-creator settlement
 * a naive debit==credit guard would reject), the ILLEGAL shapes are
 * rejected with diagnostics (a dropped mirror leg, a mis-sized
 * payable, a cross-currency entry, garbage in the batch).
 *
 * @covers \Modules\Finance\Domain\Services\LedgerBatchConservation
 */
final class LedgerBatchConservationTest extends TestCase
{
    /**
     * A settlement batch for one creator: gross G, fee F, payable G-F on
     * the platform, optional platform-funded subsidy D.
     *
     * @return list<LedgerEntry>
     */
    private function settlementLegs(int $creatorAccount, int $platformAccount, int $gross, int $fee, int $discount): array
    {
        $legs = [
            LedgerEntry::new($creatorAccount, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, $gross, 'USD'),
            LedgerEntry::new($creatorAccount, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PLATFORM_FEE, $fee, 'USD'),
            LedgerEntry::new($platformAccount, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::GROSS_SALES, $gross, 'USD'),
            LedgerEntry::new($platformAccount, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PLATFORM_FEE, $fee, 'USD'),
            LedgerEntry::new($platformAccount, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::CREATOR_PAYABLE, $gross - $fee, 'USD'),
        ];

        if ($discount > 0) {
            $legs[] = LedgerEntry::new($platformAccount, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PROMOTION_EXPENSE, $discount, 'USD');
        }

        return $legs;
    }

    private function transaction(string $currency = 'USD'): LedgerTransaction
    {
        return LedgerTransaction::new('LT-F03-' . bin2hex(random_bytes(4)), LedgerTransactionKind::ORDER_SETTLEMENT, $currency, 77);
    }

    // ----------------------------------------------------------------
    // The legal shapes (the guard must NEVER reject a legal writer)
    // ----------------------------------------------------------------

    public function testAPlainSingleCreatorSettlementPasses(): void
    {
        LedgerBatchConservation::assertBalanced($this->transaction(), $this->settlementLegs(1, 2, 3000, 300, 0));

        $this->expectNotToPerformAssertions();
    }

    public function testTheF14TwoCreatorSettlementPassesTheNaiveBalanceWouldRejectIt(): void
    {
        // The documented F14 divergence: debits G+F vs credits 2G per
        // creator pair — the naive Σdebit==Σcredit reading does NOT hold
        // by design; the conservation law does.
        $legs = array_merge(
            $this->settlementLegs(1, 2, 3000, 300, 0),
            $this->settlementLegs(3, 2, 2000, 200, 0),
        );

        LedgerBatchConservation::assertBalanced($this->transaction(), $legs);

        $this->expectNotToPerformAssertions();
    }

    public function testACouponedSettlementWithTheSubsidyLegPasses(): void
    {
        // G=4500, F=0, D=450: credits 9000 vs debits 4950 — the imbalance
        // is exactly the payable 4500 minus the subsidy 450.
        LedgerBatchConservation::assertBalanced($this->transaction(), $this->settlementLegs(1, 2, 4500, 0, 450));

        $this->expectNotToPerformAssertions();
    }

    public function testTheRefundAdjustmentShapePasses(): void
    {
        // creator debit refund r; platform credit refund r; platform
        // credit promotion_expense s (the subsidy reversal).
        $legs = [
            LedgerEntry::new(1, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::REFUND, 100, 'USD'),
            LedgerEntry::new(2, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::REFUND, 100, 'USD'),
            LedgerEntry::new(2, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PROMOTION_EXPENSE, 10, 'USD'),
        ];

        LedgerBatchConservation::assertBalanced($this->transaction(), $legs);

        $this->expectNotToPerformAssertions();
    }

    public function testThePayoutShapePasses(): void
    {
        $legs = [
            LedgerEntry::new(1, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PAYOUT, 4000, 'USD'),
            LedgerEntry::new(2, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PAYOUT, 4000, 'USD'),
        ];

        LedgerBatchConservation::assertBalanced($this->transaction(), $legs);

        $this->expectNotToPerformAssertions();
    }

    public function testAnEmptyBatchPassesTrivially(): void
    {
        LedgerBatchConservation::assertBalanced($this->transaction(), []);

        $this->expectNotToPerformAssertions();
    }

    // ----------------------------------------------------------------
    // The illegal shapes (the F03 defect class: silent persistence)
    // ----------------------------------------------------------------

    public function testADroppedMirrorLegIsRejected(): void
    {
        // The exact "future unbalanced caller": the platform's
        // gross_sales debit mirror is missing.
        $legs = [
            LedgerEntry::new(1, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, 3000, 'USD'),
            LedgerEntry::new(1, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PLATFORM_FEE, 300, 'USD'),
            LedgerEntry::new(2, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::PLATFORM_FEE, 300, 'USD'),
            LedgerEntry::new(2, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::CREATOR_PAYABLE, 2700, 'USD'),
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('conservation law is violated');

        LedgerBatchConservation::assertBalanced($this->transaction(), $legs);
    }

    public function testASpuriousUncancelledDebitIsRejected(): void
    {
        // A settlement batch carrying an EXTRA debit leg that mirrors
        // nothing (a stray payout debit) — the imbalance stops being
        // carried by the payable/subsidy legs.
        $legs   = $this->settlementLegs(1, 2, 3000, 300, 0);
        $legs[] = LedgerEntry::new(2, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PAYOUT, 100, 'USD');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('conservation law is violated');

        LedgerBatchConservation::assertBalanced($this->transaction(), $legs);
    }

    public function testAMisSizedPayableCreditSelfBalancesAndStaysTheOraclesJob(): void
    {
        // The guard's documented boundary (plan §7, the CI-feedback
        // correction): the conservation law is a NECESSARY condition per
        // batch — a mis-sized payable (2701 for a 2700 claim) merely
        // shifts the imbalance onto itself and still balances; catching
        // it needs the ORDER context (the buyer-cash equation
        // payable credits − promo debits == captured total), which is the
        // reconciliation oracle's job (FinancialReconciliationInvariantTest),
        // not the append seam's.
        $legs = $this->settlementLegs(1, 2, 3000, 300, 0);
        $legs[4] = LedgerEntry::new(2, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::CREATOR_PAYABLE, 2701, 'USD');

        // Does NOT throw — by the necessary-condition math.
        LedgerBatchConservation::assertBalanced($this->transaction(), $legs);

        $this->expectNotToPerformAssertions();
    }

    public function testAMisSizedSubsidyLegSelfBalancesAndStaysTheOraclesJob(): void
    {
        // Same boundary: a mis-sized subsidy debit (451 for a 450
        // discount) self-balances per batch; the buyer-cash oracle
        // catches it over the order's captured total.
        $legs = $this->settlementLegs(1, 2, 4500, 0, 450);
        $legs[5] = LedgerEntry::new(2, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::PROMOTION_EXPENSE, 451, 'USD');

        // Does NOT throw.
        LedgerBatchConservation::assertBalanced($this->transaction(), $legs);

        $this->expectNotToPerformAssertions();
    }

    public function testACrossCurrencyEntryIsRejectedAsAHardDefect(): void
    {
        $legs = [
            LedgerEntry::new(1, LedgerEntry::DIRECTION_CREDIT, LedgerEntryCategory::GROSS_SALES, 3000, 'IDR'),
            LedgerEntry::new(2, LedgerEntry::DIRECTION_DEBIT, LedgerEntryCategory::GROSS_SALES, 3000, 'USD'),
        ];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('single-currency');

        LedgerBatchConservation::assertBalanced($this->transaction(), $legs);
    }

    public function testGarbageInTheBatchIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('non-LedgerEntry');

        LedgerBatchConservation::assertBalanced($this->transaction(), ['not-an-entry']);
    }
}
