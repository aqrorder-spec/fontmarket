# SESSION-19 EVIDENCE LEDGER — Payment Reconciliation Remediation (F-09/F-10/F-11)

> Session: 2026-12-22 (session 19). Repair pack: user-uploaded
> `fontmarket-deep-audit-repair-pack.zip` (findings 01-REPAIR-FINDINGS).
> Evidence labels: PASS / FAIL / NOT RUN / MOCK ONLY / MANUAL REQUIRED /
> BLOCKED / N/A POST-MVP. CI-GREEN and MYSQL-CONCURRENCY-VERIFIED are kept
> as separate tiers (the repair pack's explicit rule). No owner-side
> sandbox/staging/production status is claimed anywhere in this session.

## 1. Commit register (this session)

| Commit | Kind | Content |
|---|---|---|
| `88ea610` | code | The shared settlement protocol (F-09/F-10): SettlePaymentSucceeded command, ReconciliationResult outcome semantics, webhook intake duplicate-key re-read, migration 2026-12-22-080000 (UNIQUE attempt_id + provider_txn_id), lockForUpdate repo seam, failure-injection unit lanes, the MySQL concurrency lane + phpunit testsuite |
| `94b0b46` | ci | The dedicated `MysqlConcurrency` CI step (env-gated against the mysql:8.4 service) |
| `f9063d2` | fix(test) | Lane first-run defects: config('Database') resolution (the repoint now targets the app's Config\Database instance — a framework FQCN resolves the wrong object, which left the parent on SQLite3), child module registrar (bootConsole runs no pre_system), hold timings vs child boot time, FK-safe DELETE teardown (MySQL TRUNCATE refuses FK-referenced tables) |
| `ecf3ed9` | fix(test) | Staging through the REAL Shield users schema (users.email exists only on the SQLite staging lane) |
| `c1ea19d` | fix(test) | Diagnostics: child stdout/stderr tails surface in parent failure messages; marker timeouts peek child output |
| `a5a83be` | fix(test) | attempt_ref fixture obeys the entity's PA-+22-base62 pattern (uniqid's dot was the one root cause behind all five first-run lane failures) |
| `dfad23a` | fix(test) | settle-child outcome emits the enum NAME (pure enums have no ->value); no double pipe close after proc_close |

The five intermediate failing runs (51036897233 / 51039158548 /
51040103114 / 51042518154 / 51043678909) are the honest debugging
path, kept as history per the reconcile-not-erase rule; every root
cause is fixed in the register above.

## 2. CI evidence — the code-carrying run

**Run `51044926139` on main `dfad23a` (2026-12-22 11:23) — `success`,
every step green:**

| Step | Result |
|---|---|
| composer install from the committed composer.lock (ADR-0017) | PASS |
| `php spark list` (ADR-0014 install gate) | PASS |
| Migration gate — inventory | PASS — 33 file(s) across 18 namespace(s) |
| Migration gate — clean-DB pre | PASS |
| `migrate --all` (incl. the new 2026-12-22-080000 settlement invariants migration) | PASS |
| Migration gate — post | PASS — **64 tables / 81 FK / 111 unique indexes** (109 + 2 new uniques on payment_transactions), history 33/33 == inventory, no pending |
| migrate:status no-pending assertion | PASS |
| Main suite (`--testsuite Tests`) | PASS — 1204 tests / 5021 assertions / 0E/0F (5 skipped = the concurrency lane's env-gated skip inside the main-suite invocation — by design) |
| Security suite | PASS — 229 tests / 706 assertions |
| **MySQL 8.4 concurrency suite (the F-10 evidence step)** | **PASS — OK (5 tests, 525 assertions)** — real mysql:8.4 service, independent child processes |
| composer audit --locked | exit 0 (recorded; triage = owner decision) |
| Frontend build (npm) | PASS |

Local evidence (PHP 8.4.28 sandbox, SQLite lane): combined single-process
`vendor/bin/phpunit` — **1438 tests / 5726 assertions, 0E/0F** (10 skips =
the 5 concurrency lanes counted twice: the combined run traverses the
Tests-suite directory and the MysqlConcurrency suite); `--testsuite Tests`
1204/5020; `--testsuite Security` 229/706; local migration gate chain on a
disposable SQLite: 33 files, history 33/33 == inventory, 64 tables / 80 FK
/ 49 unique; `composer validate --strict` PASS; `php spark list` PASS;
`composer audit --locked` no advisories; `npm install && npm run build`
green; `php -l` clean on every changed file; `git diff --check` clean.

## 3. F-09 — closed IMPLEMENTED + VERIFIED (unit-tier) + regression-proven

Root cause (reproduced before editing): `ReconcilePayments::synchronize()`
returned void and swallowed settlement failures (catch Throwable →
rollback → log) while `reconcile()` incremented `synchronized`
unconditionally — a rolled-back settlement reported green.

Repair: the settlement now returns an explicit
`ReconciliationResult` (scanned / committed / alreadySettled /
unresolved / failed); `committed` is counted ONLY after `transCommit()`
returns true; every non-confirmed outcome (rolled-back effect failure,
commit-refused, ambiguous-commit throw) counts as `failed` — never
`synchronized`; the spark line prints all five counters; a failed
settlement is auditable as the `synchronization-failed` note (never a
success-shaped audit row).

Failure-injection lanes (tests/unit/Modules/Payment/
ReconcilePaymentsTest.php — 12 tests / 80 assertions):

| Injection seam | Outcome |
|---|---|
| payment_transactions insert throws | failed=1, committed=0, no markPaid, no outbox event, no settlement-success audit, no open transaction |
| attempt updateStatus throws | failed=1, same no-success-effects block |
| order markPaid HARD failure (not the designed InvalidTransition swallow) | failed=1, no outbox/audit |
| outbox append throws | failed=1, no success audit |
| audit writer throws | failed=1, never committed |
| transaction machinery refuses (transBegin false — the CI4 connection's own refusal surface; the harness-permitted stand-in for the commit-level machinery failure) | failed=1, zero writes, provider inquiry still observable |
| failure note lane | the failure is audited with outcome=synchronization-failed |

CI4 4.7 transaction semantics were verified against the LOCKED vendor
source before designing: `transCommit(): bool` (false = refused, e.g. the
MySQLi deadlock-1213 path where the server already rolled back); thrown
commit = ambiguous (never claimed rolled back, never claimed
synchronized); nested transactions commit at the outermost level only;
`transStatus()` flags silent statement failures without throwing unless
transException is on — the settlement protocol checks it explicitly
before every commit.

## 4. F-10 — closed IMPLEMENTED + VERIFIED (MYSQL-CONCURRENCY-VERIFIED tier, CI)

Root cause (reproduced before editing): every settlement writer
(webhook payment_succeeded, reconciliation) did application-level
find-then-insert pre-checks with NO serialization; `payment_transactions`
carried no UNIQUE on attempt_id or provider_txn_id; the webhook intake
insert had no duplicate-key handling. Two workers / a webhook and a
reconciliation could both pass their pre-checks and both insert verified
settlement rows.

Repair (three layers, one protocol):

1. **One serialization point** — `SettlePaymentSucceeded`, used by BOTH
   the webhook and the reconciliation: transBegin (refusal = typed
   failure, zero writes) → `lockForUpdate(attemptId)` (MySQL InnoDB
   `SELECT ... FOR UPDATE` via the repository contract's new seam; the
   SQLite lane takes the plain in-transaction re-read) → canonical state
   re-read AFTER the lock (already-verified → ALREADY_SETTLED with zero
   writes; pending row → guarded markVerified; no row →
   `findByProviderTxnId` domain guard → recordVerified insert) → attempt
   status machine → guarded markPaid → outbox + audit + the webhook's
   processed_at stamp through the in-transaction callback →
   transStatus() pre-commit check → three-valued commit (confirmed /
   refused+rollback+typed failure / thrown = typed ambiguous failure).
2. **Schema invariants** — migration 2026-12-22-080000:
   `uk_payment_transactions_attempt_id` (one transaction row per attempt
   — the singular findForAttempt contract, finally DB-enforced) +
   `uk_payment_transactions_provider_txn_id` (one provider transaction
   identity settles one attempt; nullable column — NULLs distinct on
   both MySQL and SQLite). The plain keys are dropped only AFTER the
   uniques exist (MySQL errno 1553 FK-cover discipline). Reversible
   down(). Deliberately NOT added: UNIQUE(order_id) — a failed attempt's
   row plus the retry's verified row is a legitimate order history; the
   one-paid-transition invariant stays with the order state machine,
   which the lock protocol now serializes with.
3. **Webhook intake duplicate-key handling** — `handle()`'s intake
   insert catches the duplicate-key race and re-reads the canonical row
   (resume/duplicate semantics), never surfacing a raw DB error.

**MySQL 8.4 concurrency evidence — the CI step, INDEPENDENT child
processes (one CI4 boot + one MySQL connection each), real commands,
real schema — 5 tests / 525 assertions, all green (run 51044926139):**

| Scenario | Outcome |
|---|---|
| S1 two reconciliation workers, same attempt, simultaneous | exactly one committed settlement; the loser resolves already-settled; failed=0; ONE verified row; one outbox event; one paid transition |
| S2 webhook entering while the settlement lock is observably held | the webhook BLOCKS on FOR UPDATE, the holder commits, the webhook re-reads canonical state → already-settled, processed, no second settlement |
| S3 the same provider transaction id for two attempts | the schema UNIQUE rejects the second settlement while the first holds/commits; exactly ONE row for the identity; the loser reports the typed/DB failure; no terminal regression |
| S4 duplicate webhook delivery racing the intake | the UNIQUE provider_event_id duplicate-key path provably executed (intakeDuplicateKeys=1), the canonical row re-read resolves it, one webhook row, one settlement, one paid transition |
| S5 worker killed mid-settlement (holding the lock) | MySQL rolls the open transaction back — zero partial state (undispositioned row, nothing settled, nothing paid); the retry of the SAME event resumes the row and settles cleanly |

Scheduler posture (app/Config/Tasks.php reviewed): payment:reconcile
hourly; overlapping runs are now safe by the lock protocol (the second
run serializes on the attempt row and resolves already-settled) —
previously overlap safety rested on application-level pre-checks only.

Outbox and audit writer were re-verified (repair-pack "Additional review
scope"): both participate in the caller's transaction through the shared
connection, both deliberately propagate insert failures — no
false-success emission path existed there; the false-success defect was
exclusively the swallowed synchronize() outcome (F-09) plus the missing
serialization (F-10).

## 5. F-11 — closed IMPLEMENTED + VERIFIED (docs)

`docs/PROGRESS.md`'s stale header ("All work authored; tests not
executed (WAV-01)") replaced with the accurate separation: automated
tests RUN IN CI on every push (suites + migration gates on MySQL 8.4 +
the concurrency suite), while owner-side staging/production verification
remains the WAV-01 owner gate and is never implied by a green CI run.
Cross-book reconciliation register: SESSION-19-RECONCILIATION.md
(living docs refreshed to the session-19 baseline: README banner +
latest-run, PROGRESS header + session row, audit README index, module
completion matrix Payment row + baseline, flow CSV ci_run cells +
reconcile row, SDD ledger change log, memory entry; historical
session-18 evidence documents left untouched as point-in-time records).

## 6. Residual risks + honest tiers

- MYSQL-CONCURRENCY-VERIFIED covers the five scripted race shapes at
  CI scale; owner-side production observability (lock-wait monitoring,
  reconcile runbook alerts on `failed > 0`) remains owner action.
- PayPal provider-side integration remains OWNER-GATED (W4): the
  settlement protocol is provider-agnostic; no PayPal sandbox/live drill
  was executed in this session (MOCK-CONTRACT tier for adapter
  internals is unchanged from session-15/16 evidence).
- The concurrency lane's children use test-owned gateway doubles (the
  signature-verification layer itself is covered by the existing
  FakeGatewayHmac + WebhookRoute lanes); the settlement protocol under
  test is fully real (repos, lock, transactions, order seam, outbox,
  audit, schema uniques).
- Payment reconciliation is CI-verified end-to-end; per the repair
  pack's release decision, production readiness still requires the
  owner's W-gate evidence — nothing in this session claims it.
- Gate floors: unchanged minimums (70 FK / 40 unique) with the observed
  counts now 81 FK / 111 unique on MySQL (docblock updated in
  MigrationsGateCommand).

## 7. Owner actions preserved (unchanged, never claimed)

W1/W2/W3/W4/W6, WAV-01, DEC-IDR-PAYMENT-ROUTE — all untouched. No
owner-side sandbox/staging/production status was checked, implied, or
recorded as complete by this session.
