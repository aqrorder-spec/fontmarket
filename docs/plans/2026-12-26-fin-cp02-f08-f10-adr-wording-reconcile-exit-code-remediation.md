# FIN-CP02/F08+F10 Remediation — ADR-0029 Wording Correction + Reconcile-Refunds Exit-Code Contract

- **Batch:** FIN-CP02-F08-F10-REM (findings F08 (P3, docs) + F10 (P3, ops))
- **Date:** 2026-12-26 · **Baseline:** `255e5ea` (CI 51812099776 SUCCESS — the F02–F07 closure ledger commit).
- **Source findings:** [docs/audit/FIN-CP02/REA-MAP.md](../audit/FIN-CP02/REA-MAP.md) §9 F08/F10; [FIN-CP02-REPORT.md](../audit/FIN-CP02/FIN-CP02-REPORT.md) §4: F08 *"ADR-0029 webhook bound-check wording drift — Docs correction"*; F10 *"reconcile-refunds CLI exit 0 with manual-review backlog — Ops decision"*.
- **Discipline:** spec-first + TDD; the owner's `lanjut disposisi F08/F10 (kecil)` instruction authorizes resolving both dispositions agent-side. F08 is a docs-only correction (ADR-0036 D4 amendment precedent — dated inline amendments, the decision record stays intact). F10's ops decision is resolved: **the manual-review backlog is operator attention, not success** (exit-code-based scheduling must be able to see it).

---

## 1. Problem (REA re-verified at `255e5ea`)

**F08 — ADR-0029 describes a bound check the webhook refund lane does not contain.** Two drifted statements vs the code at baseline:

1. Decision 3 (PAY-002) says *"both refund writers (`ProcessRefund`, the refund_processed webhook lane) bound the new refund against the unrefunded remainder."* Reality: `refundedTotalMinorFor()` has exactly ONE production caller — `ProcessRefund.php:215`. The webhook refund lane (`ProcessWebhook.php:697-803`) never opens a NEW reservation: a movement replay resolves through the composite anchor `findByProviderRefundId` into the recorded-only/no-effect arm, and a novel movement only ever CONVERGES an existing OPEN reservation (requested|approved) through the exact-identity correlation ladder + the finalizer's guarded transition. The cap is enforced where reservations are created — `ProcessRefund` alone.
2. Decision 4 (PAY-003/PAY-006) says *"The refund lane resolves movement replays through the composite anchor BEFORE the bound check."* Reality: the lane contains no bound check at all — the finalizer's exact-identity agreement (expected amount/currency/capture against the OPEN row) IS the lane's guard. The invariant holds (over-refunding is impossible because no new reservation is ever written on this lane); the documentation misdescribes the mechanism.

**F10 — `ReconcileRefundsCommand` returns exit 0 whenever `$result->failed === 0`** (`ReconcileRefundsCommand.php:94`): a scan that routes reservations into the durable manual-reconciliation backlog (or a scan over an already-non-empty operator worklist) exits as SUCCESS. Exit-code-based scheduling (cron wrappers, `&&`-chains, alerting on non-zero) treats "operator attention required" as "nothing to do" — the backlog never surfaces through the only channel a scheduler reads.

## 2. Fix design

**F08 — dated inline amendments to ADR-0029 Decisions 3 & 4** (docs only; the historical decision record is preserved, the drifted descriptions are corrected to match the code, each amendment marked `FIN-CP02/F08 correction 2026-12-26`):

1. Decision 3's "both refund writers … bound" → `ProcessRefund` — its sole production caller — bounds each NEW refund; amendment note records the drift and the actual webhook-lane posture (converge-only, never opens a reservation).
2. Decision 4's "BEFORE the bound check" → "BEFORE the exact-identity correlation ladder and the finalizer's guarded transition"; amendment note records that the lane contains no bound check and names the real guards (composite anchor replay resolution + the finalizer's exact-identity agreement).
3. The ADR-0029 status line gains the amendment marker (the ADR-0036 D4 precedent).

**F10 — the exit-code contract as a pure mapper in the Application layer** (repo convention: Presentation CLI wrappers stay thin, the testable logic lives in `Application/Commands`):

1. New `Modules\Payment\Application\Commands\ReconcileRefundsExitCode` (final, static): `resolve(int $failed, int $openManualCases): int` →
   - `0` (CLEAN): scan completed, zero failures, EMPTY manual-review worklist — the only success;
   - `1` (SCAN_FAILURE): transport/lookup failures occurred — the pre-existing exit-1 semantics, unchanged; takes precedence over the backlog signal (a failed scan is the louder alert);
   - `2` (MANUAL_REVIEW_BACKLOG): clean scan but the durable operator worklist (`RefundRecoveryCaseRepository::listOpen`) is non-empty — THE F10 correction: manual-review backlog ≠ success.
2. `ReconcileRefundsCommand::run` fetches the worklist ONCE before the summary write, colors the summary line green only for the clean case, lists the backlog as before, and returns `ReconcileRefundsExitCode::resolve($result->failed, count($cases))` — one-line delegation, the CLI stays thin.
3. The command docblock documents the 0/1/2 contract as the operator-facing surface (exit-code-based scheduling reads this; the dry-run note unchanged: classification-only also signals the backlog honestly).

Design decisions recorded: the backlog signal is the DURABLE worklist (`listOpen`, across runs), not the per-scan `manualReviewHeld` count (this scan's new holds) — the finding's exact concern is the durable backlog a scheduler must see; failure precedence (1 over 2) so a retry-on-failure wrapper keeps retrying scan failures rather than switching to an attention alert; no new CLI flag, no output-format change (the worklist listing already prints) — only the exit code + color carry the correction.

**Zero schema paths.** PK/FK property audit (standing instruction): N/A — no migration; migrations:gate manifest + Schema Contract Matrix unchanged.

## 3. TDD plan (red → green)

1. **T1 (unit, new `ReconcileRefundsExitCodeTest`):** the four-lane contract — clean scan (0/0) → exit 0; scan failures (failed>0, empty backlog) → exit 1 (pre-existing semantics preserved); failure precedence (failed>0 AND backlog>0) → exit 1; clean scan with a non-empty manual-review backlog (0, >0) → exit 2 — **the F10 red case**: against the unpatched seam the backlog lane has no distinct representation at all (the command's return collapses it to 0), so the mapper does not exist and the test cannot compile — the red state is structural.
2. **T2 (wiring, argued):** the command delegates in one line and fetches the worklist before the summary write (color now keys on the same clean-vs-attention decision as the exit code — green only when clean). No Presentation-layer test harness exists in the repo (verified: no command class is instantiated anywhere in tests/); the contract lives in the Application mapper per convention and the wrapper is inspected.

## 4. Acceptance criteria

1. T1 green in CI; full suite green on the pushed batch (all lanes: unit + integration + mysql-concurrency zero skips + feature; migrations:gate PASSED; composer audit 0; schema matrix untouched — zero schema paths).
2. ADR-0029 Decisions 3 & 4 match the code at `255e5ea`+; REA-MAP F08 row + the §10 ADR-0029 verdict updated (F08 drift corrected; remaining ADR-0029 exception: F09 only).
3. Exit-1-on-failure behavior unchanged for every existing caller; a manual-review backlog now exits 2.
4. Ledger rows recorded; F08 + F10 marked CLOSED in the audit trail (§4 dispositions + the remediation addendum's remaining-owner-side list).

## 5. Out of scope (owner-side, never implied)

F09 (SettlePaymentSucceeded's documented exception posture — accepted, recorded); F11's residual cosmetic comment drift; F12/F13 observational postures; F14 + PD-02/PD-03/PD-04 policy decisions; PRODUCTION_GAPS_DEFERRED (live provider credentials, production isolation, thresholds/SLO tuning). The reconcile cadence itself stays ADR-0034 owner-side.

## 6. Evidence plan + honesty notes

Local php lane unavailable (F01–F07 precedent): red states argued in §3, CI is the sole executor. Push at batch completion, monitor CI to GREEN, record run ids in the ledger rows. The backlog-exit semantics are a design act under the owner's disposition authorization — recorded here, not silently defaulted.
