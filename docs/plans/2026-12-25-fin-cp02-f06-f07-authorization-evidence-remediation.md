# FIN-CP02/F06+F07 Remediation — Enforced Operator Authorization (manual refund resolution) + HTTP-Proven Finance Denial

- **Batch:** FIN-CP02-F06-F07-REM (findings F06 (P3) + F07 (P3))
- **Date:** 2026-12-25 · **Baseline:** the F02→F03 batch lineage (this batch rides after B/C per the run plan).
- **Source findings:** [docs/audit/FIN-CP02/REA-MAP.md](../audit/FIN-CP02/REA-MAP.md) §9 F06/F07; [FIN-CP02-REPORT.md](../audit/FIN-CP02/FIN-CP02-REPORT.md) §4: F06 *"refund-resolution CLI actor self-asserted (no in-code permission gate) — Policy decision (procedural vs enforced authorization)"*; F07 *"authenticated-unauthorized route denial not HTTP-proven — Coverage addition candidate"*.
- **Discipline:** spec-first + TDD; sanctioned source-change batch. The owner's `lanjut auto F02–F07` instruction authorizes resolving F06's policy decision agent-side: **ENFORCED** (the fail-closed posture consistent with every other security check in the audit).

---

## 1. Problem (REA re-verified at `34aec1b`)

**F06 — `spark payment:resolve-refund <ref> --decision --evidence --by=<operatorUserId>` resolves a recovery case with a SELF-ASSERTED operator id** (`ResolveRefundCommand.php:58-66` → `ResolveRefundManually.php:85-102`): nothing verifies the operator is a real principal holding a payment/refund permission. The audit's §6 security check 3 ("manual recovery requires actor + evidence") is PARTIAL — evidence enforced, actor authenticity procedural. The operator's attestation IS the disposition authority for money movement — the authority itself was never verified.

**F07 — the authenticated-unauthorized denial of `/admin/finance*` is proven only at the Authorizer level** (`FinanceAccessTest::testBuyerIsDeniedTheLedgerReadPermission` — a hand-built `ActorContext`, no HTTP request). The guest redirect is HTTP-proven; the buyer/creator denial over a real authenticated request is not.

## 2. Fix design

**F06 — the operator gate at the USE-CASE seam (covers the CLI and any future surface):**

1. `ActorContextFactory::forUserId(int): ?ActorContext` (new static, `app/Common/Authorization`): resolves a principal by id against Shield's `UserModel` (groups via the same `AuthGroups` matrix resolution as `build()`), **without touching the ERN-2 request-scoped build() counter**; null when the id names no user (a self-asserted id that matches nothing fails closed).
2. `ResolveRefundManually::handle` gates FIRST, before anything else: an operator that is null (unknown principal) or lacks `Permissions::FINANCE_REFUNDS_PROCESS` (held by the `finance` group; the admin `*` wildcard covers admins) → audited refusal (`payment.manual_resolution_refused_unauthorized`, target the operator id, with refund_ref + required permission) + typed `RuntimeException` — fail closed, zero state movement.

Design decisions (recorded): the gate lives in the use case (not the CLI) so every caller is covered; the permission is `finance.refunds.process` — the existing refund-processing vocabulary in the group matrix; `LatePaymentRecoveryCommand`'s `--by` is a note-annotator on a different surface with no payments-ops permission in the vocabulary — recorded as an owner-side follow-up (inventing a `payments.*` permission is a policy act, not a remediation default).

**F07 — coverage (feature lane, the Engagement `stageUser`/`loginShieldUser` idiom):** an authenticated buyer (and an authenticated creator) requests `GET /admin/finance` over HTTP → the **403 denied state** is asserted (`assertStatus(403)` + `assertSee('Permission denied', 'h2')` + `assertDontSee('Totals — last 30 days')` — no data leak). The audit's §6 check 1 and the FIN-INV/PPD posture move from "Authorizer-level" to HTTP-proven.

**Zero schema paths.** PK/FK property audit (standing instruction): N/A — no migration; migrations:gate manifest + Schema Contract Matrix unchanged.

## 3. TDD plan (red → green)

1. **T1 (unit, `ReconcileRefundsTest` + `RefundRecoveryLifecycleTest` staging updates):** every existing `handle(..., operatorId, ...)` lane now stages a REAL authorized principal (finance-group Shield user); the existing resolution semantics assertions stay untouched. Red against the unpatched seam: with the gate installed and NO staging, every lane refuses — the staging IS the red-state harness.
2. **T2 (unit, new negative lanes):** an operator id that names no principal → typed refusal + `payment.manual_resolution_refused_unauthorized` audited + no refund/outbox movement; a REAL principal in the buyer group → same refusal.
3. **T3 (MySQL concurrency, R12):** the racing operators staged via `insertAuthorizedOperator()` (finance group) — the R12 lane semantics (one decision commits, the loser gets the typed conflict) unchanged.
4. **T4 (feature, F07):** the two new HTTP denial tests above; the existing guest-redirect + Authorizer-level lanes kept (defense-in-depth evidence).

## 4. Acceptance criteria

1. T1–T4 green in CI; full suite green on the pushed batch.
2. Zero authorized-operator behavior change: a finance-group operator resolves exactly as before (same locks, same CAS, same stamps).
3. Ledger rows recorded; F06 + F07 marked CLOSED in the audit trail (§6 checks 1 & 3 move to HOLDS).

## 5. Out of scope (owner-side, never implied)

LatePaymentRecoveryCommand's `--by` note-annotator (needs a payments-ops permission-vocabulary decision); F14 + PD-02..04; PRODUCTION_GAPS_DEFERRED.

## 6. Evidence plan + honesty notes

Local php lane unavailable (F01/F02 precedent): red states argued in §3, CI is the sole executor. Push at batch completion, monitor CI to GREEN, record run ids in the ledger rows.
