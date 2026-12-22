# SESSION-19 DISCOVERY — Payment Reconciliation Remediation (F-09/F-10/F-11)

> Repair pack source: user-uploaded `fontmarket-deep-audit-repair-pack.zip`
> (01-REPAIR-FINDINGS / 02-FILE-MANIFEST / 03-SESSION-19-AGENT-PROMPT /
> 04-SOURCE-LINKS / README). Mission: close F-09, F-10, F-11 — actual
> source-code refactoring, not documentation-only recommendations.

## 1. Repository baseline (verified live, never assumed)

| Item | Observed | Verdict |
|---|---|---|
| Local `main` HEAD | `aca4d8e56a65b2ba4eccc84bf054c5f164b8d111` | == audit baseline HEAD |
| `origin/main` after fetch | `aca4d8e56a65b2ba4eccc84bf054c5f164b8d111` | in sync, main has NOT moved |
| Working tree | clean (only untracked local artifacts: `package-lock.json`, `writable/*.sqlite`) | safe to branch edits off main |
| Latest CI run | `50979240225` on `aca4d8e` — success (docs-only) | matches "Latest inspected run" in the pack |
| Latest code-carrying CI run | `50977156856` on `c1c2242` — success | matches the pack |
| Green streak | 6 consecutive successes through `aca4d8e`; the 4 failures before them are the documented session-17 debugging runs (preserved as history per policy) | baseline trustworthy |

**The audit package is NOT stale.** All pack findings were re-verified in
code this session before any edit (below).

Sandbox posture: recycled since session 18 — PHP 8.4.28 re-provisioned from
the cached Debian pool debs (`scripts/provision_php.sh`), composer vendor
intact, PHPUnit 10.5.67 operational. **MySQL 8.4 is not installable in this
sandbox** (no mysqld; Debian pool carries MariaDB, which is NOT MySQL 8.4
evidence). The MySQL 8.4 lane therefore executes in CI only, where the
`mysql:8.4` service container exists; local runs use the SQLite lane and
label the concurrency evidence accordingly (never SQLite-as-MySQL).

## 2. F-09 root cause — CONFIRMED in code

`ReconcilePayments::synchronize()` (modules/Payment/Application/Commands/
ReconcilePayments.php):

- returns `void`; catches `Throwable` → `transRollback()` → `log_message` →
  **swallows the failure**;
- caller `reconcile()` executes `$this->synchronize(...); $synchronized++;`
  unconditionally — a rolled-back settlement is counted as `synchronized`
  and reported green by `spark payment:reconcile`;
- the audit row ('payment.reconciled' with the committed-settlement
  context) lives INSIDE the transaction, so a rolled-back run leaves no
  audit trace of the failure — only the error log line; the result array
  `{scanned, synchronized, unresolved}` cannot express "failed".

CI4 4.7 transaction semantics verified against the LOCKED vendor source
(`system/Database/BaseConnection.php`, `MySQLi/Connection.php`):

- `transBegin()/transCommit()/transRollback(): bool` — commit failure is a
  `false` return (MySQLi `_transCommit()` returns false on the
  server-rolled-back/deadlock 1213 path) or a thrown
  `mysqli_sql_exception` (driver sets `mysqli_report(MYSQLI_REPORT_ALL &
  ~MYSQLI_REPORT_INDEX)`) — commit outcomes are three-valued: confirmed /
  refused / ambiguous-throw;
- nesting: inner `transBegin` increments depth; only the OUTERMOST
  begin/commit/rollback acts — the Order seam's `transact()` therefore
  joins the payment-side transaction on the same shared connection
  (verified in `MutateOrderStatus.php`);
- `query()` failures inside a transaction flag `transStatus()` and only
  throw under `transException(true)` — the unit harness enables it; the
  production default is the silent-flag path, so the settlement protocol
  must ALSO check `transStatus()` explicitly before claiming a commit.

## 3. F-10 root cause — CONFIRMED in code

All verified settlement writers and their pre-checks:

| Writer | Pre-check before its transaction | Serialization |
|---|---|---|
| `ProcessWebhook::applyPaymentSucceeded` | `findForAttempt` + `findByProviderTxnId` (find-then-insert) | none |
| `ProcessWebhook::applyPaymentFailed` | `findForAttempt` | none |
| `ReconcilePayments::synchronize` | `findVerifiedForAttempt` only — **blind insert**: it does not even check `findForAttempt`, so a pending/failed transaction row for the same attempt would be bypassed | none |
| webhook intake row (`handle()`) | `findByProviderEventId` (find-then-insert against UNIQUE `provider_event_id`) | DB unique, but the duplicate-key exception path is UNHANDLED → two concurrent deliveries of one event race the insert and the loser throws a raw DB error instead of resolving the canonical row |

Schema baseline (migrations 2026-12-18-080000 + 2026-12-22-050000):

- `payment_transactions`: `attempt_id` **plain KEY**, `provider_txn_id`
  **plain KEY** — uniqueness is domain-side only (the contract's own
  docblock admits it); no DB guarantee that one attempt settles once or
  that one provider transaction settles one attempt;
- `payment_webhook_events`: `provider_event_id` UNIQUE (the PAY-004 anchor)
  — already correct, kept;
- `payment_attempts`: `attempt_ref`/`idempotency_key` UNIQUE.

Consequence: two reconciliation workers, or a webhook and a reconciliation
worker, both pass their pre-checks and both insert `payment_transactions`
rows for the same attempt (double verified settlement → double
`payment.succeeded` outbox events; the order side is only saved by the
snapshot gate + TransitionGuard, which is an application-level check, not a
concurrency guarantee). SQLite tests never see this (no real parallel
writers); the CI MySQL runs never exercised parallel settlement either.

Outbox (`DatabaseOutbox`) and audit writer (`DatabaseAuditWriter`) were
re-verified: both participate in the caller's transaction through the
shared connection and deliberately do not swallow insert failures — the
false-success problem is purely the swallowed `synchronize()` outcome
(F-09) plus the missing DB serialization (F-10).

Scheduler posture (`app/Config/Tasks.php`): `payment:reconcile` is already
wired hourly; overlap safety is not provided by the tasks library — it will
now be provided by the settlement lock protocol (an overlapping second run
serializes on the attempt row and resolves already-settled).

## 4. Repair design (implemented this session)

### 4.1 Shared settlement protocol (both webhook and reconciliation)

New Payment-internal application command
`SettlePaymentSucceeded` — the single serialization point:

1. `transBegin()` — a `false` return is a typed failure (`transaction not
   opened`); no writes happen;
2. `attempts->lockForUpdate($attemptId)` — **InnoDB `SELECT ... FOR
   UPDATE` on the attempt row** (driver-aware: the MySQLi repo compiles the
   projection select and appends `FOR UPDATE`; the SQLite lane degrades to
   a plain re-read inside the caller's transaction, where single-writer
   serialization already holds);
3. re-read canonical state AFTER the lock: `transactions->findForAttempt`
   → already-verified → `ALREADY_SETTLED` (transaction closed cleanly, no
   writes); pending row → `markVerified` (TransitionGuard-guarded);
   no row → domain `findByProviderTxnId` guard → insert `recordVerified`;
4. amount/currency for the verified row come from the LOCKED attempt row
   (the trusted persisted snapshot, not the report payload);
5. attempt status machine (TransitionGuard) → `SUCCEEDED`;
6. guarded `markPaid` (skip/log when the order is past `pending_payment`);
   webhook-only effects (the `processed_at` stamp) run through an
   in-transaction callback parameter;
7. `outbox->append(PaymentSucceeded)` + `audit->record` in the same
   transaction;
8. pre-commit `transStatus()` check (covers the silent-failure mode) and
   three-valued commit handling: confirmed → `COMMITTED`; refused (false)
   → rollback + typed `commitRefused`; thrown → typed `ambiguousCommit`
   (never claimed as synchronized, never claimed as rolled back).

Typed failure surface: `SettlementFailure` (application exception) — the
webhook rethrows it (controller 500 → provider redelivers, unchanged
posture); reconciliation catches it and counts `failed`.

### 4.2 Reconciliation outcome semantics (F-09)

`ReconcilePayments::reconcile()` now returns a `ReconciliationResult` DTO:
`scanned / committed / alreadySettled / unresolved / failed` — `committed`
is counted ONLY after a confirmed commit; rolled-back, refused, and
ambiguous commits count as `failed`; attempts found verified under the
lock (raced between the cheap pre-check and the lock) count as
`alreadySettled`. The spark command prints all five counters.

### 4.3 Database invariants (F-10) — reversible migration

`2026-12-22-080000_AddSettlementInvariantsToPaymentTables`:

- `payment_transactions.attempt_id` UNIQUE (replacing the plain lookup key —
  the unique key serves the same lookup): at most one transaction row per
  attempt — the domain's own singular `findForAttempt` contract, finally
  enforced by the schema; consequently the settlement path for an attempt
  is one-row-only, so "one attempt → at most one verified settlement";
- `payment_transactions.provider_txn_id` UNIQUE (nullable; MySQL and
  SQLite both treat NULLs as distinct, so pending/null rows are unaffected):
  one provider transaction identity settles at most one attempt;
- `payment_webhook_events.provider_event_id` UNIQUE — pre-existing, kept
  (one webhook provider/event identity).

Deliberately NOT added: UNIQUE on `payment_transactions.order_id` — one
order may legitimately carry a failed attempt's transaction row plus the
retry attempt's verified row; the "one order → one paid transition"
invariant stays owned by the order state machine + TransitionGuard, which
the lock protocol now serializes with. Duplicate-key races on the new
uniques are handled by re-reading canonical persisted state — never by
translating the DB error into success.

### 4.4 Webhook intake duplicate-key handling

`handle()`'s intake insert is wrapped: on a duplicate-key (a concurrent
delivery of the same event won the UNIQUE insert), the canonical row is
re-read and processing follows the existing resume/duplicate semantics.

### 4.5 MySQL 8.4 concurrency lane (F-10 evidence)

New `tests/mysql-concurrency/` lane (CI-only execution against the
`mysql:8.4` service; skips cleanly when the MySQL env is absent so local
SQLite runs stay green and honest):

- independent PHP child processes (proc_open, one CI4 boot each, their own
  MySQL connection) driving the REAL `ProcessWebhook` / `ReconcilePayments`
  commands over the REAL migrated MySQL schema;
- scenarios: two reconciliation workers settling the same attempt
  simultaneously; webhook + reconciliation simultaneously; the same
  provider transaction id presented for two attempts; duplicate webhook
  delivery while the first delivery is in-flight (deterministic
  lock-hold via the in-transaction callback marker); retry after
  interrupted worker (undispositioned row resumed);
- invariant assertions on the persisted state: exactly one verified
  transaction row, one `payment.succeeded` outbox event, one paid order
  transition + history row, one webhook disposition, attempt terminal
  state correct, amounts/currency from the trusted snapshot.

## 5. Findings that did NOT survive code inspection (dismissed with proof)

None this session — all three audit findings (F-09, F-10, F-11) reproduced
against the live baseline before editing. The pack's file manifest matched
the working tree exactly.

## 6. Execution order

Refactor + tests first (F-09/F-10 code), then the migration + inventory
gate updates, then the F-11 documentation reconciliation, then the full
verification gate chain, then the evidence ledger and push. Evidence labels
follow the pack's vocabulary (PASS / FAIL / NOT RUN / MOCK ONLY / MANUAL
REQUIRED / BLOCKED / N/A POST-MVP; CI-GREEN vs MYSQL-CONCURRENCY-VERIFIED
kept separate).
