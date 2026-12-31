# PM-RIDER-02 — the bare-transaction class, the honest 29, and the fixture bombs (SPEC / PLAN / SDD)

**Source recommendation:** `docs/audit/LEDGER-SWEEP-2026-12-30-OPEN-ITEMS.md` §2 A1 + §3 (batch 2), the user's directive 2027-01-01: "PM-RIDER-02 (kelas transaksi-kosong 42 berkas + bom fixture 2027-06-01, zero-schema)".
**Entry state (first-hand this session):** remote `main` HEAD `04204ef` (WO Phase 7 close, docs-only); code-carrying `0308ced` (CI `52980511562` success). Local toolchain re-established first-hand (static PHP 8.4.13 + SQLite via the CI4 `SQLite3` driver): full Tests suite = **2416 tests / 10504 assertions / 2 instrument-only failures / 90 skips** (the two: `SparkCommandDiscoveryTest` — `php spark list` fatals under the static binary on `SUPPORTPATH` resolution; `TemplateCommandsBoundaryTest::testAFailedAuditRowRollsTheUpdateBack` — the shared-builder LIMIT state-leak emits `UPDATE … LIMIT`, invalid only on this static SQLite 3.45.2 without `SQLITE_ENABLE_UPDATE_DELETE_LIMIT`; both green on CI's Ubuntu builds — recorded as the instrument's two known deltas, subtracted from every RED/GREEN reading below).

## 0. The honest census (reconciliation of the sweep's "42")

First-hand at `04204ef`: files calling `->transBegin(` under `modules/` **without** reading `->transStatus(` = **29** (Asset 2 · Catalog 22 · Checkout 2 · License 2 · Order 1), plus 12 files that DO read transStatus (Engagement 10 — the series-accepted manual shape; Identity/DatabaseProvider; Payment/SettlePaymentSucceeded) and one docblock false positive (`Payment/Application/Exceptions/SettlementFailure.php` — prose only, no call). The ledger sweep's "42 across 8 modules" counted Engagement 10 (which reads transStatus — its 10/10 was PM-AUD-04's own finding), the Identity infra file and the docblock artifact under a looser criterion. **The gate states what it counts** (inventory §13 discrepancy 2): calls of `->transBegin(` in code, under `modules/`, with no `->transStatus(` read and no `AtomicTransaction` usage in the same file.

## 1. SPEC

1. **The architecture gate (RED driver):** `tests/architecture/NoBareTransactionTest.php` — every file under `modules/` calling `->transBegin(` must also read `->transStatus(` (or route through `AtomicTransaction::run`). Expected RED: exactly the 29 files, read by name.
2. **The conversion (the CRE-03 / PM-RIDER-01 recipe):** the 27 plain-shape files (24 Catalog + 2 Checkout + Order repo insert) + Asset's 4 blocks (CompleteUploadSession 1, ProcessUploadSession 3) become `AtomicTransaction::run('<table>#<id>', closure)` — begin/reset/poison-check/commit-refused/ambiguous semantics from the battle-tested kernel (`tests/unit/Common/Tx/AtomicTransactionTest.php`, ADR-0029). Catch-extras (ProcessUploadSession's `deleteQuietly` of the minted-but-unreferenced final key) are preserved by wrapping the `run()` in the file's existing try/catch minus the manual rollback.
3. **The 2 License raced-arm files keep their deliberate manual control** (bounded restarts / early rollback + committed-state re-derivation — PM2-LIC-01/02): they gain the missing fail-closed floor — a `transStatus` read immediately before the final `transCommit()`, the Engagement-accepted shape.
4. **Boundary lanes (failure-injection, one per touched module — the ADM-01/CRE-03 recipe):** a failing audit/outbox/items write inside the boundary must leave ZERO business rows (Catalog, Asset, Checkout, License, Order). These are regression lanes: they pin today's thrown-failure behavior so the conversion cannot silently change it.
5. **The fixture bombs (Lesson 47's family):** defuse `CheckoutConfirmPaymentRouteTest:467` + `CheckoutReturnCaptureTest:292` (`2027-06-01`) and **`PurgeExpiredUploadSessionsTest:69` (`2027-01-01 10:00:00` — detonates at 10:00 UTC TODAY)** to windows computed from the test clock. Finance period queries and RefundRetryPolicy dates are pure roundtrip pins (verified — no run-time evaluation; not bombs).
6. **Zero schema paths** (S1 — `identity_tokens UNIQUE(user_id, purpose)` — stays EXCLUDED per the directive); zero owner decisions; no credentials; no production touch.

## 2. PLAN (execution order)

| # | Step | Verification |
|---|---|---|
| 1 | Write the gate; run it | RED = exactly 29 (locally, SOLO) |
| 2 | Write the 5 boundary-lane files | green before AND after the conversion (regression pins) |
| 3 | Defuse the 3 fixture bombs | full suite locally: same 2 instrument failures only |
| 4 | Convert the 27 plain-shape files + Asset's 4 blocks; add the 2 License floors | gate GREEN; full suite locally: no new failures |
| 5 | Commit + push (PAT) | CI green (all steps read via the jobs API) |
| 6 | Docs: inventory block, SDD ledger row, MEMORY lessons, register/matrix re-cite, PROGRESS, README pointer | §10.2 validator green in Docs Audit Sync |
| 7 | §16-style close-out in session + agent memory | — |

Deferred (recorded, NOT silently dropped): the ledger sweep's A2 (failure masks), A3/A4/A5/A6 (Catalog P4 hardening + COV residuals), A7/A9 (payout race, dead class, Identity lanes), §5's twelve ledger disagreements, and S1 (schema) — each is its own next batch; nothing of them is executed here.

## 3. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| Gate criterion | `->transBegin(` call in code (not prose) with no `->transStatus(`/`AtomicTransaction` in file | states the scanned path + the call-vs-docblock distinction; the honest 29 |
| Conversion target | `AtomicTransaction::run` (kernel ADR-0029) for plain shapes; transStatus floor for the two raced-arm License files | the kernel adds notOpened/commitRefused/commitAmbiguous arms the raw primitive lacks; the raced arms' restart semantics can't live in a closure |
| Catch-extras | preserved by wrapping `run()` in the existing catch minus manual rollback | ProcessUploadSession's orphaned-final-key cleanup must survive |
| Cache invalidation / staging cleanup | stays AFTER `run()` returns (post-commit) | a rollback must never drop a live cache entry / delete referenced bytes |
| Boundary lanes are regression pins, not RED drivers | the thrown-failure rollback already held pre-conversion | the gate is the RED driver; the lanes pin behavior across the conversion |
| Fixture windows | computed from the test clock (`date('Y-m-d H:i:s', time() ± …)`) | Lesson 47: fix the class, not the instance |
| Local instrument deltas | 2 known failures subtracted from every reading | honesty of the RED/GREEN observations |

## 4. Acceptance criteria

- [ ] The gate RED at 29 observed locally, then GREEN after conversion.
- [ ] Full Tests suite locally: 2416+ tests with only the 2 instrument failures (plus new green lanes).
- [ ] CI at the batch head: every step success, read step-by-step through the jobs API.
- [ ] The 3 bombs defused; a grep for `'2027-` in tests/ shows only pure-computation pins.
- [ ] Zero migration files touched (PK/FK posture unchanged — schema contract untouched).
- [ ] Docs Audit Sync (with the §10.2 matrix validator) green at the evidence commit.
- [ ] No credential requested/echoed; no owner gate closed; no decision invented.
