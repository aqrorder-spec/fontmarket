<?php

declare(strict_types=1);

namespace Modules\Finance\Domain\Services;

use Modules\Finance\Domain\Entities\LedgerEntry;
use Modules\Finance\Domain\Entities\LedgerTransaction;
use Modules\Finance\Domain\Enums\LedgerEntryCategory;
use RuntimeException;

/**
 * FIN-CP02/F03 — the runtime T-account conservation guard
 * (docs/plans/2026-12-25-fin-cp02-f03-conservation-guard-remediation.md;
 * finding docs/audit/FIN-CP02/REA-MAP.md §9 F03; the FIN-INV-04 verdict).
 *
 * This ledger is a T-ACCOUNT design (F14, documented divergence): the
 * naive "Σdebit == Σcredit per transaction" reading does NOT hold — a
 * 2-creator settlement posts debits G+F against credits 2G. The law
 * the design actually enforces (oracle-asserted globally by the
 * FIN-CP02 REC lanes) is:
 *
 *   Σcredits − Σdebits == Σ creator_payable credits − outstanding subsidy
 *                       + Σ tax_liability credits − Σ tax_liability debits
 *   where outstanding subsidy = Σ promotion_expense debits − credits
 *
 * i.e. the per-batch imbalance must be EXACTLY the payable claim minted
 * plus the platform subsidy absorbed plus the OUTSTANDING tax liability
 * (D17-BUILD-01: the collected tax credits the platform's liability and
 * a refund reversal debits it back — both carry, exactly like the
 * subsidy pair). Every mirrored family (gross, fee, refund, payout)
 * pairs a debit with a credit across accounts and cancels; only the
 * creator_payable credit legs, the promotion_expense legs and the
 * tax_liability legs may carry the difference. Any future unbalanced
 * caller — a missing mirror leg, a mis-sized subsidy, a typo'd amount —
 * would otherwise persist SILENTLY; this guard rejects it at the
 * append seam, BEFORE any database write (defense in depth over the
 * construction-and-tests-only posture the audit found).
 *
 * Additionally: every entry must carry the transaction's currency —
 * cross-currency batches are a hard defect (FIN-INV-11's canonical
 * single-currency ledger; the writers are single-currency by design).
 *
 * BOUNDARY (documented, the CI-feedback correction): the law is a
 * NECESSARY condition per batch — a MIS-SIZED payable or subsidy leg
 * merely shifts the imbalance onto itself and still balances; catching
 * mis-sized money requires the ORDER context (the buyer-cash equation
 * payable credits − promotion_expense debits == captured total), which
 * is the reconciliation oracle's job (FinancialReconciliationInvariant
 * Test), not the append seam's. What the seam DOES catch: dropped
 * mirror legs, spurious uncancelled legs, cross-currency entries.
 *
 * @covers FIN-002 FIN-INV-04
 */
final class LedgerBatchConservation
{
    /**
     * Assert the conservation law over one append batch.
     *
     * @param LedgerTransaction     $transaction the transaction being appended
     * @param list<LedgerEntry>     $entries     the batch's entries
     *
     * @throws RuntimeException conservation violated (or a cross-currency
     *                          entry) — the append must be rejected before persisting
     */
    public static function assertBalanced(LedgerTransaction $transaction, array $entries): void
    {
        $credits        = 0;
        $debits         = 0;
        $payableCredits = 0;
        $promoDebits    = 0;
        $promoCredits   = 0;
        $taxCredits     = 0;
        $taxDebits      = 0;

        foreach ($entries as $entry) {
            if (! $entry instanceof LedgerEntry) {
                throw new RuntimeException(sprintf(
                    'Ledger append rejected for txn_ref "%s": the batch carries a non-LedgerEntry value.',
                    $transaction->txnRef,
                ));
            }

            if ($entry->currency !== $transaction->currency) {
                throw new RuntimeException(sprintf(
                    'Ledger append rejected for txn_ref "%s": entry currency "%s" disagrees with the transaction currency "%s" — a ledger transaction is single-currency.',
                    $transaction->txnRef,
                    $entry->currency,
                    $transaction->currency,
                ));
            }

            $amount = $entry->amountMinor;

            if ($entry->isCredit()) {
                $credits += $amount;

                if ($entry->category === LedgerEntryCategory::CREATOR_PAYABLE) {
                    $payableCredits += $amount;
                }

                if ($entry->category === LedgerEntryCategory::PROMOTION_EXPENSE) {
                    $promoCredits += $amount;
                }

                if ($entry->category === LedgerEntryCategory::TAX_LIABILITY) {
                    $taxCredits += $amount;
                }
            } else {
                $debits += $amount;

                if ($entry->category === LedgerEntryCategory::PROMOTION_EXPENSE) {
                    $promoDebits += $amount;
                }

                if ($entry->category === LedgerEntryCategory::TAX_LIABILITY) {
                    $taxDebits += $amount;
                }
            }
        }

        $imbalance = $credits - $debits;
        $carried   = $payableCredits + $promoCredits - $promoDebits + $taxCredits - $taxDebits;

        if ($imbalance !== $carried) {
            throw new RuntimeException(sprintf(
                'Ledger append rejected for txn_ref "%s": the T-account conservation law is violated — Σcredits−Σdebits is %d but the payable+subsidy+tax legs carry %d (payable credits %d, promotion_expense debits %d − credits %d, tax_liability credits %d − debits %d). Every mirrored family (gross/fee/refund/payout) must pair debit-with-credit; only the creator_payable credits and the promotion_expense legs may carry the difference.',
                $transaction->txnRef,
                $imbalance,
                $carried,
                $payableCredits,
                $promoDebits,
                $promoCredits,
                $taxCredits,
                $taxDebits,
            ));
        }
    }
}
