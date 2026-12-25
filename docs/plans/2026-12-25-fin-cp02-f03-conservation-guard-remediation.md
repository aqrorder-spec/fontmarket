# FIN-CP02/F03 Remediation — Runtime T-Account Conservation Guard at the Append Seam

- **Batch:** FIN-CP02-F03-REM (finding F03, severity P2)
- **Date:** 2026-12-25 · **Baseline:** the F02 batch lineage (CI feedback-fix pushed as `cde4db4`; this batch rides on top of the F04+F05 staging per batch order B→C in the run plan).
- **Source finding:** [docs/audit/FIN-CP02/REA-MAP.md](../audit/FIN-CP02/REA-MAP.md) §9 F03; [FIN-CP02-REPORT.md](../audit/FIN-CP02/FIN-CP02-REPORT.md) §4: *"No runtime Σdebit==Σcredit guard in appendTransaction — FIN-INV-04 holds by construction and tests only; any future unbalanced caller persists silently. Remediation candidate (defense-in-depth in appendTransaction)."*
- **Discipline:** spec-first + TDD; sanctioned source-change batch.

---

## 1. Problem (REA re-verified at `34aec1b`)

`DatabaseLedgerTransactionRepository::appendTransaction` (`modules/Finance/Infrastructure/Repositories/DatabaseLedgerTransactionRepository.php:34-104`) validates NOTHING about the batch's arithmetic: it inserts the transaction row and the entry rows inside one DB transaction and commits. The T-account conservation law holds today only by construction (the three writers are correct) and by the REC oracle tests — a FUTURE unbalanced caller (a dropped mirror leg, a mis-sized subsidy, a typo'd amount, a cross-currency entry) would persist silently.

The naive guard is WRONG for this design: the ledger is a T-account model (F14, documented divergence) — the literal per-transaction `Σdebit == Σcredit` does NOT hold (a 2-creator settlement posts debits G+F against credits 2G). The law this design enforces (oracle-asserted globally by the FIN-CP02 REC lanes, `FinancialReconciliationInvariantTest` §conservation):

```
Σcredits − Σdebits == Σ creator_payable credits − outstanding subsidy
outstanding subsidy = Σ promotion_expense debits − Σ promotion_expense credits
```

Every mirrored family (gross_sales, platform_fee, refund, payout — a debit and a credit of the same amount+category across the creator/platform accounts) cancels; only the `creator_payable` credit legs and the `promotion_expense` legs may carry the difference (the payable claim minted and the platform subsidy absorbed).

## 2. Fix design

- **`Modules\Finance\Domain\Services\LedgerBatchConservation::assertBalanced(LedgerTransaction, array $entries): void`** — a PURE domain service (the `RefundAllocationMath` pattern): sums the batch per direction/category, asserts the conservation law above, and additionally asserts every entry carries the transaction's currency (a ledger transaction is single-currency — FIN-INV-11's canonical discipline; the writers are single-currency by design, a violation is a hard defect). Rejections are typed `RuntimeException` with full diagnostics (imbalance vs carried legs).
- **`appendTransaction` calls the guard as its FIRST statement** — before `transStart()`, zero database work — an unbalanced batch is rejected at the seam, never persisted (and, composed with F02, a rejected settlement propagates to the outbox retry instead of vanishing).
- **Zero schema paths, zero writer changes** — the three legal writer shapes (settlement incl. the F-03 subsidy leg, refund adjustment delta legs, payout legs) satisfy the law exactly; the guard is additive defense-in-depth for FUTURE callers. PK/FK property audit (standing instruction): N/A — no migration; migrations:gate manifest + Schema Contract Matrix unchanged.

Law verified by hand over the three writer shapes (integer arithmetic, exact):
- settlement (gross G, fee F, coupon D, per creator): `Σc−Σd = 2G−(G+F+D) = G−F−D == payable(G−F) − subsidy(D)` ✓
- refund adjustment (delta r, subsidy delta s): `Σc−Σd = s == promoCredits(s)` ✓
- payout (A): `Σc−Σd = 0` ✓

## 3. TDD plan (red → green)

1. **T1 `LedgerBatchConservationTest` (unit, pure law):** the legal shapes pass — single-creator settlement, the F14 2-creator settlement (debits G+F vs credits 2G — the case a naive guard would reject), a couponed settlement with the subsidy leg, the refund-adjustment shape, the payout shape, an empty batch (trivially 0==0). The illegal shapes are rejected — a dropped platform mirror debit (the exact "future unbalanced caller"), a mis-sized payable credit, a cross-currency entry, a non-LedgerEntry value in the batch.
2. **T2 `LedgerAppendConservationTest` (integration, the seam):** over the REAL repository on the migrated SQLite schema — (a) a valid settlement batch appends and its entries persist (the guard is pass-through for legal writers); (b) an unbalanced batch throws BEFORE any write: zero `ledger_transactions`/`ledger_entries` rows persist.
3. **T3 (kept, must stay green):** the REC oracle conservation lanes, every settlement/refund/payout integration lane, the MySQL-concurrency lanes — all legal batches pass the guard unchanged (happy-path byte-identical).

**Red proof:** T1's rejection cases fail against `34aec1b` (no guard existed — nothing rejected anything); T2(b) persisted rows. CI executes (no local PHP runtime, §6).

## 4. Acceptance criteria

1. T1/T2 green in CI; full suite green on the pushed batch (Tests + Security + MysqlConcurrency + migrations:gate + composer audit + vite).
2. Zero happy-path behavior change: every existing writer's batches pass the guard with identical persisted shapes.
3. Ledger rows recorded (SDD_LEDGER / PROGRESS / MEMORY); F03 marked CLOSED in the audit trail.

## 5. Out of scope (owner-side, never implied)

F14 (the T-account model itself stays the documented owner decision — the guard ENCODES the documented law, it does not decide the design); F06/F07 (own batch); PD-02..04; PRODUCTION_GAPS_DEFERRED.

## 6. Evidence plan + honesty notes

Local php lane unavailable in this sandbox (F01/F02 precedent): red states argued in §3, CI is the batch's sole executor. Push at batch completion, monitor CI to GREEN, record run ids in the ledger rows. No new scale lane: the guard is O(entries) integer arithmetic before the append — no measurable latency claim beyond that statement.

---

## 7. CI-feedback correction (run 51810263234 @ 319ac33 — the guard fired on CI for real)

The guard's first CI exposure produced exactly the evidence a defense-in-depth seam should:

1. **FinanceRepositoryTest (2 errors — the guard correctly REJECTED the fixtures):** the read-path aggregation fixture (`appendLedgerFixture`) booked a CREATOR-ONLY batch (credit gross + debit fee/refund/payout, NO platform mirror, NO payable leg) — an unbalanced caller by the law. Fix: the fixture now books the legal settlement shape (creator legs + the platform mirror + the payable credit); the aggregation numbers are IDENTICAL because `netMinorForCreator`/`totalsForPeriod` filter `owner_type='creator'` — the platform legs are invisible to the read paths under test.
2. **Two of the batch's OWN unit tests were mathematically over-claiming (2 failures):** `testAMisSizedPayableCreditIsRejected` and `testAMisSizedSubsidyLegIsRejected` asserted rejections that the law CANNOT make — the law is a NECESSITY per batch, and a mis-sized payable (2701 for a 2700 claim) or subsidy (451 for 450) merely shifts the imbalance onto itself and still balances; catching mis-sized money needs the ORDER context (the buyer-cash equation), which is the reconciliation oracle's job, not the append seam's. Fix: both cases became DOCUMENTED-BOUNDARY tests (assert the non-throw + the explanation), the service docblock states the boundary, and a genuinely-rejected case was added (`testASpuriousUncancelledDebitIsRejected` — a stray uncancelled payout debit on a settlement batch).

The corrections are part of the batch's honest history: the guard's scope is exactly "dropped mirror legs / spurious uncancelled legs / cross-currency entries / garbage batches"; mis-sized payable/subsidy stays oracle-side (the buyer-cash equation over the order context).
