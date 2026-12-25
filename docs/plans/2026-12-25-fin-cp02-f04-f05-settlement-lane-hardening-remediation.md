# FIN-CP02/F04+F05 Remediation — Settlement/Payout Currency Re-Assertion + Settlement Audit Inside the Boundary

- **Batch:** FIN-CP02-F04-F05-REM (findings F04 (P3) + F05 (P3))
- **Date:** 2026-12-25 · **Baseline:** `main @ 5ac5b8a` (F02 batch pushed; CI monitored) — code staged on top of F02 because F05's rollback semantics depend on F02's propagation fix (see §1).
- **Source findings:** [docs/audit/FIN-CP02/REA-MAP.md](../audit/FIN-CP02/REA-MAP.md) §9 F04/F05; [FIN-CP02-REPORT.md](../audit/FIN-CP02/FIN-CP02-REPORT.md) §4: F04 *"Currency whitelist not re-asserted at settlement/payout — Remediation candidate (small)"*; F05 *"settlement audit row outside the ledger commit — Remediation candidate"*.
- **Discipline:** spec-first + TDD; sanctioned source-change batch.

---

## 1. Problem (REA re-verified at `34aec1b`)

**F04 — the canonical currency whitelist (`Common\Money\SupportedCurrencies`, IDR+USD, owner decision 2026-12-22) is NOT re-asserted at three money lanes:**

- `RecordOrderSettlement.php` — the settlement lane reads `orders.currency` and only checks `'' !== $currency`; an unsupported stored value flows straight into `ledger_accounts`/`ledger_transactions`/`ledger_entries` writes (upstream `PlaceOrder :211` gates in_list, so this is defense-in-depth — the transitively-held verdict FIN-INV-11/PARTIAL).
- `RequestPayout.php` — the currency parameter flows raw into the creator-account anchor (`account_key 'creator:{id}:{currency}'`), the request row, the outbox event and the audit row; an unsupported value (or a differently-cased one — `'usd'` would create a SEPARATE account bucket) performs account side effects before any policy check.
- `ProcessPayout.php` — the stored request row's currency flows into the account anchor + ledger append without a whitelist re-assertion.

The refund lane (`RecordRefundAdjustment`, P2-RR-08/ADR-0036) already canonicalizes exactly once and holds fail-closed — this batch mirrors that vocabulary on the remaining three lanes.

**F05 — `RecordOrderSettlement` writes its `'finance.order_settlement_recorded'` audit row AFTER `appendTransaction`'s own commit** (`RecordOrderSettlement.php:212-225` vs `appendTransaction`'s transStart): an audit-write failure leaves a SETTLED ledger without its audit trail — asymmetric with the refund/payout lanes, whose audit rows are written fully in-boundary (`AtomicTransaction`), so a failure rolls everything back together.

**Order dependency (why this batch rides on F02):** with the pre-F02 swallow, an in-boundary settlement failure was masked AND the outbox row lied 'processed'. F02's propagation + the drain's bounded retry make an F05 rollback-and-throw a RETRIED outcome instead of an invisible loss — the two findings' remediations compose.

## 2. Fix design

**F04a — `RecordOrderSettlement` (canonicalize → fail-closed auditable hold):** the snapshot currency is canonicalized exactly once (`strtoupper(trim(...))`); a missing currency keeps the existing logged skip; an UNSUPPORTED currency now HOLDS fail-closed exactly like the refund lane's P2-RR-08 vocabulary:

- `'finance.settlement_held_currency_invalid'` audit row (`order`, order_id, currency) + error log + `return 0` — no account, no ledger transaction, no entries, never a reinterpretation.
- The canonicalized value is the only value that flows downstream (accounts/entries/transaction/audit).

**F04b — `RequestPayout`:** `SupportedCurrencies::assertSupported($currency)` immediately after the amount validation, BEFORE the account anchor lock/create, the request insert, the outbox append and the audit row: unsupported/empty throws `InvalidArgumentException` (the controller's existing `Throwable` arm renders the fail-closed message; zero side effects). The returned CANONICAL currency flows downstream (account key, row, event, audit) — `'usd'` no longer mints a second account bucket.

**F04c — `ProcessPayout`:** the stored request row's currency is re-asserted at entry (before the boundary, zero side effects yet): unsupported → typed `RuntimeException` (fail closed; the request stays `approved` for ops; no account/ledger movement). The stored value itself flows downstream (rows are canonical since RequestPayout now guarantees it).

**F05 — `RecordOrderSettlement` boundary:** the booking section — platform/creator account resolution, the entries construction (incl. the F-03 subsidy leg), `appendTransaction`, and the `'finance.order_settlement_recorded'` audit row — moves inside ONE `AtomicTransaction::run('order_settlement#{id}')` boundary (the refund/payout lane shape): an audit-write failure now rolls the ledger append AND the lazily-created account rows back together (the asymmetric-vs-refund/payout finding closes). Pre-boundary work (snapshot read, paid-status check, idempotency read, per-creator aggregation, the coupon funding guard, the commission snapshot read) stays outside — pure reads, unchanged. Nested `transStart`/`transComplete` inside `appendTransaction` joins the outer boundary by CI4's depth counter (the exact pattern the refund/payout lanes run in CI on MySQL 8.4).

**Zero schema paths: no migration; guards/math/ledger shapes untouched.** PK/FK property audit (standing instruction): N/A — zero schema paths; migrations:gate manifest + Schema Contract Matrix unchanged.

## 3. TDD plan (red → green)

1. **T1 (unit, RecordOrderSettlementTest):** an `'EUR'` snapshot currency → `handle()` returns 0, `'finance.settlement_held_currency_invalid'` audited, zero transactions/entries/accounts written (the in-memory doubles expose every one); a lowercase-but-supported `'usd'` settles on the CANONICAL `'USD'` bucket. Red against the unpatched command: EUR settles (the guard does not exist).
2. **T2 (unit, RequestPayoutTest):** `'EUR'` → `InvalidArgumentException`, zero request rows/outbox events/audit records/account rows; `'usd'` → succeeds with `$view->currency === 'USD'` and the account keyed `creator:{id}:USD`. Red: EUR would hit the ledger path.
3. **T3 (integration, SettlementBoundaryTest — REAL SQLite schema):** (a) an `order.paid` settlement with a THROWING audit writer → the failure propagates and ZERO `ledger_transactions` / `ledger_entries` / `ledger_accounts` rows persist (the whole F05 boundary rolled back; pre-fix red state: the ledger rows persisted before the audit threw); (b) an `'EUR'` orders-row over the real snapshot seam → held outcome, zero rows, audited.
4. **T4 (integration, ProcessPayoutSerializationTest):** an approved payout request row carrying `'EUR'` → typed `RuntimeException`, request stays `approved`, zero payout_transactions/ledger rows. Red: the EUR row would book.
5. **Kept:** all existing settlement/payout/oracle lanes must stay green unchanged (happy paths are byte-identical: same entries, same anchors, same audit shapes — the boundary wraps but does not alter them; REC-01..12, ProcessPayoutSerializationTest's three-lane family, RequestPayoutTest's rejection/happy families).

## 4. Acceptance criteria

1. T1–T4 green in CI; the full suite (Tests + Security + MysqlConcurrency + migrations:gate + composer audit + vite) green on the pushed batch.
2. Happy-path behavior byte-identical (no entry/anchor/audit-shape changes); failures fail closed with auditable outcomes.
3. Ledger rows recorded (SDD_LEDGER / PROGRESS / MEMORY); F04 + F05 marked CLOSED in the audit trail.

## 5. Out of scope (owner-side, never implied)

F03 (own batch — the appendTransaction conservation guard); F06/F07 (own batch); F14 + PD-02..04; PRODUCTION_GAPS_DEFERRED.

## 6. Evidence plan + honesty notes

Local php lane unavailable in this sandbox (F01/F02 precedent): red states argued in §3, CI is the batch's sole executor. Push at batch completion, monitor CI to GREEN, record run ids in the ledger rows. No new scale lane: the boundary adds one wrapping BEGIN/COMMIT on the settlement path (same statement set as the refund lane) — no new measurement claim.
