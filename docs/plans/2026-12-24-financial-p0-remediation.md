# Financial P0 Remediation — Payment/Order/Checkout/Finance invariants (2026-12-24)

> Superpowers pipeline deliverable (REA → this plan → TDD batches → review → push-per-batch).
> Audit baseline: `ad90b21bc412961c00d2a1d65b8e14e1b71a345a` (the wave-4 docs close-out commit).
> Scope: the five confirmed P0 financial findings (F-01..F-05) from
> `FINANCIAL-P0-REMEDIATION-INSTRUCTIONS.md` (upload; audit prompt of 2026-12-24).
> Each finding is REA-verified against the baseline before its batch is implemented.

## Execution model (unchanged from waves 3/4)

- Local lane: static PHP 8.4.13 (`/home/z/php/bulk/php`) — full `Tests` + `Security` suites on
  SQLite, schema-contract fixtures + `--check-only`. MysqlConcurrency runs in CI (MySQL 8.4);
  the MariaDB side is covered by the schema-contract-matrix workflow.
- Push policy (client rule #5): push to `main` with PAT when a BATCH completes and the local
  suite is green; monitor the Actions run to completion before the next batch.
- Each batch = logical commits + docs ledger updates (SDD_LEDGER/PROGRESS/MEMORY/TRACEABILITY).
- Working rules from the instructions (§2.2) apply verbatim: AtomicTransaction everywhere, locks
  re-read inside the enforcing transaction, provider I/O outside transactions, integer minor
  units + explicit currency, stable business-source anchors, outbox/audit atomic, race tests.

## Batch 1 — F-01: initiation must not report success before a confirmed local commit

REA finding (against `ad90b21`): `InitiatePayment::initiate()` calls the provider, then opens a
RAW `db()->transBegin()` for attempt+outbox+audit and calls `transCommit()` WITHOUT checking
begin/commit results — a failed begin/commit still falls through to `return new
PaymentInstruction(...)` (lines 154–193). The provider payment exists while the local anchor may
not: a later `payment_succeeded` webhook hits `latestForOrder() === null` and is consumed as a
processed NO-OP (`ProcessWebhook::applyPaymentSucceeded`, line 293) — the provider payment is
orphaned irreversibly. Additionally `FakePaymentGateway::createPayment()` mints a NEW session
per call (no idempotency-key dedup), so a retry of the same key creates a second provider payment
in the default posture (PayPal dedups by PayPal-Request-Id; the fake must mirror it).

Remediation design — **two-phase initiation with a durable pre-call intent row**:

1. **Phase A (AtomicTransaction #1):** insert the attempt row BEFORE the provider call —
   status `initiated` (no new enum state; the machine is untouched), `provider_reference` NULL,
   `redirect_url` NULL, real `idempotency_key` + `expires_at`. This row is the durable anchor
   that (a) a webhook arriving during/after an ambiguous initiation resolves against
   (`latestForOrder` finds it), and (b) recovery re-reads by key.
   Audit action: `payment.initiation_opened`.
2. **Provider call** outside any transaction (unchanged posture).
3. **Phase B (AtomicTransaction #2):** `lockForUpdate` re-read + conditional
   `recordSession(attemptId, providerReference, redirectUrl, expiresAt)` —
   `UPDATE ... WHERE id=? AND provider_reference IS NULL`; `affectedRows === 1` means THIS
   caller recorded the session → append the `PaymentInitiated` outbox event + audit
   `payment.initiated` inside the same transaction. Losers re-read the winner's row.
4. **Provider failure:** the phase-A row stays `initiated` + null reference (durable, visible
   in ops/reconciler); audit `payment.initiation_failed`; throw `GatewayUnavailable` — never a
   normal instruction.
5. **Transaction failures:** every phase wrapped in `Common\Tx\AtomicTransaction` —
   `notOpened`/`silentFailure`/`commitRefused`/`commitAmbiguous` all surface typed; no code
   path returns an instruction after an unconfirmed commit.
6. **Ambiguity recovery:** on a phase-B `TransactionFailure`, re-read by idempotency key:
   reference landed → return the instruction (RECOVERED — commit landed); else re-run phase B
   once; a second failure throws the new typed
   `PaymentInitiationAmbiguous` (order id, idempotency key, provider reference) — the visible
   operational exception the instructions demand.
7. **Replay:** same key → the same attempt row; a phase-A-only row (null reference, e.g.
   after a provider failure) is RE-OPENED through the same provider call (adapter dedups by
   idempotency key) + phase B — one attempt row + one provider payment per key, ever.
8. **`FakePaymentGateway::createPayment` dedups by idempotency key** (mirrors PayPal's
   PayPal-Request-Id): repeated key → the SAME session reference + result.

| # | Task | Files | Test |
|---|------|-------|------|
| 1a | Interface: `recordSession(int $attemptId, string $providerReference, string $redirectUrl, string $expiresAt): bool` (conditional single-writer write; returns whether THIS call wrote) on the attempt repository contract. | `PaymentAttemptRepositoryInterface.php` | interface + impl lanes |
| 1b | Implementations: Database (conditional UPDATE + affectedRows) + InMemory test fake. | `DatabasePaymentAttemptRepository.php`, `tests/_support/Payment/InMemoryPaymentAttemptRepository.php` | unit |
| 1c | Command rewrite: two-phase flow per design above. | `InitiatePayment.php` | lanes below |
| 1d | Typed exception `PaymentInitiationAmbiguous` with order/key/reference context. | `Domain/Exceptions/` | lane |
| 1e | Fake adapter idempotency-key dedup on createPayment. | `FakePaymentGateway.php` | unit |
| 1f | Webhook lane: `applyPaymentSucceeded` settles against the intent row (unchanged code — proven by a new lane where the attempt carries NULL provider_reference). | `ProcessWebhookTest.php` (new lane only) | unit |

F-01 required lanes (per instructions §F-01): success persists attempt+outbox+audit; provider
failure → no instruction; write-failure-before-commit rolls back attempt+outbox+audit as one
unit (SQLite integration lane with the REAL Database repository — the in-memory fake cannot
prove rollback); commit ambiguity → no normal success + recovery without duplicates
(StubConnection-injected command, scriptable transCommit throw — the AtomicTransactionTest
pattern); retry same key → one logical attempt + one provider payment; webhook during the
initiation window is not consumed as a no-op.

## Batch 2 — F-02: order expiry + capture/settlement coordination

REA notes (from the instructions + source walk during batch 2): `ExpireOrdersCommand` flips
`pending_payment` orders to `expired` without touching the payment attempt (may stay
`initiated`/`redirected`); `CapturePendingPayment`/`ReconcilePayments`/`SettlePaymentSucceeded`
decide on payment-attempt state without consistently validating the canonical order state, so
a captured payment can commit "payment success" while the order transition is skipped —
captured funds detached from fulfillment/finance (`order.paid` never fires).

Design (per instructions): canonical eligibility in the capture decision; one documented lock
order (order row BEFORE attempt row — both expiry and capture lock in that order and re-read
inside the enforcing transaction); a durable late-payment recovery state when the provider
captures after expiry (idempotent by provider reference + order/attempt identity); the
reconciler excludes expired orders from normal capture and processes late-payment recovery
separately. Detailed REA + file plan lands in this batch's commit message.

## Batch 3 — F-03: coupon funding + settlement allocation

REA notes (from the instructions): `ConfirmCheckout` writes item discount 0 + item totals from
undiscounted unit price; `RecordOrderSettlement` aggregates item totals without the order-level
discount — allocation basis 4,500 while 4,050 captured; no funding source exists. Design:
explicit funding-policy configuration boundary (seller-funded vs marketplace-funded — the PRD's
coupon is a marketplace promotion, verified during REA), immutable order/coupon discount
snapshot, deterministic integer minor-unit allocation with a documented remainder rule,
balanced ledger legs including the subsidy leg, refund reversals on the same snapshot.

## Batch 4 — F-04: refund cumulative cap serialization

REA notes: `ProcessRefund` reads cumulative refunded BEFORE its transaction; webhook refund
lanes lock the webhook event row, not a shared refund-cap anchor — two different refund IDs can
both pass the remaining-balance check. Design: the original payment transaction row as the
common lock anchor (FOR UPDATE) for ALL refund entry points; reservation persisted under the
same transaction before the provider call; ambiguous provider outcomes keep the reservation;
unique (provider, provider_refund_id) preserved + local refund-operation identity; MySQL
concurrency lanes for the two-race outcomes.

## Batch 5 — F-05: payout reservation per (creator, currency)

REA notes: `PayableQuery` ignores in-flight requests; `RequestPayout` inserts without a shared
lock — two requests reserve the same payable. Design: a canonical `payout_balance` anchor row
per (creator_id, currency) (UNIQUE, safe create-before-lock), `available = ledger_payable −
active_reservations` computed INSIDE the `AtomicTransaction` after lock+re-read; reservation
lifecycle explicit (requested/approved/processing reserved; rejected/cancelled release once;
failed per retry policy; completed converts without double deduction); `ProcessPayout` locks
in the same documented order; `PayableQuery` exposes payable/reserved/available separately;
MySQL concurrency lanes for the concurrent-request race.

## Release gate (instructions §9)

Tracked in the remediation ledger row for this wave: all five invariant checklists, MySQL 8.4 +
MariaDB 11.4 matrix runs, schema-contract + CI green, migration/rollback notes, observability
lanes (§7), and the before/after invariant summary.

## Batch 6 — F-06: the CI-feedback remediation batch (the MySQL-lane close-out)

> The final post-F-05 CI run (`4d15864` → run `51428563098`) failed the
> MysqlConcurrency suite (8 errors + 2 failures) — plus three earlier
> per-batch red runs (51421896851 / 51424158515 / 51426270169, whose
> `to`-reserved-word / LIKE-operator / updated_at-staging lane bugs were
> each fixed in the following batch's commit). REA of the FINAL run
> surfaces three lane/schematic root causes; the batches were pushed on
> local (SQLite) gates only — the local lane cannot prove the CI-only
> MySQL lane, and the run-monitoring rule was not held. This batch fixes
> all three, reruns the full local gate, pushes, and MONITORS the Actions
> run to completion before the docs close-out.

REA findings (run `51428563098` job log, all inside the MysqlConcurrency suite):

1. **`ledger_entries.direction` is `VARCHAR(4)`** while the domain
   vocabulary is `'debit'` (5 chars) / `'credit'` (6 chars) —
   `LedgerEntry::DIRECTION_*` constants and every production ledger write
   use them. MySQL strict mode rejects the write (`Data too long for
   column 'direction'` — the PayoutConcurrencyTest seeding died there);
   SQLite ignores declared widths, so every local lane stayed green and
   the P1/P2 evidence never ran. This is a LATENT PRODUCTION SCHEMA BUG,
   not just a test bug: on a real MySQL deployment every
   `RecordOrderSettlement`/`RecordRefundAdjustment`/`ProcessPayout` ledger
   write would fail. Fix: migration
   `2026-12-24-160000_WidenLedgerEntryDirection` (VARCHAR(6), NOT NULL
   preserved — the SQLite `modifyColumn` rebuild turns an unspecified
   `null` into a nullable column, so `null => false` is explicit) +
   deliberate contract regen (35 migration files, fingerprint added) +
   inventory/fixtures floors 34→35.
2. **The refund children default `actorId` to 9** (`settle_child.php`
   refund mode: `$args['actorId'] ?? 9`) — no `users` row 9 exists, and
   `refunds.actor_id` carries an FK to `users`. On InnoDB the INSERT
   fails INSIDE the open `AtomicTransaction`, where CI4 does not throw
   (`transDepth > 0`, `transException` off) but only flags
   `transStatus()` → `TransactionFailure::silentFailure` — exactly the
   `[tx:refunds#RF-…] a statement failed silently` every refund child
   reported (R1 both children, R2 both, R3 manual). SQLite ignores FKs
   (`PRAGMA foreign_keys = OFF` by default in the CI4 lane), so the local
   gate could not see it. Fix: `RefundConcurrencyTest` stages the buyer
   id and passes it per child (`actorId` now REQUIRED by the refund mode
   — omitting it fails loudly, never silently).
3. **The lane teardown table list predates the finance lane**: it never
   deletes `ledger_entries` / `ledger_transactions` / `payout_requests` /
   `ledger_accounts`, so once the Payout seeding wrote its first
   `ledger_accounts` row, `DELETE FROM users` failed on
   `ledger_accounts_creator_id_foreign` — and because the failed teardown
   left the rows behind, EVERY later test's teardown (the five Settlement
   ones) errored on the same FK. Fix: the cleanup list grows to the full
   FK-safe child-first order (entries → transactions → payout_requests →
   accounts → … → users).

Also verified while REA-ing: `audit_logs.action` is VARCHAR(191)
(`finance.refund_requested` fits), `refunds`/`payout_requests` column
widths are sufficient for every value the lane writes, and the Expiry
trio was already green at the tip — no further MySQL-only hazards found.

| # | Task | Files |
|---|------|-------|
| 6a | Migration widening `direction` to VARCHAR(6) NOT NULL, with a fail-loudly-narrowing `down()` | `modules/Finance/Database/Migrations/2026-12-24-160000_WidenLedgerEntryDirection.php` |
| 6b | Deliberate contract regen: new file in `migration_files` (sorted), `module_migration_file_count` 34→35, new blob fingerprint, `migration_source` refreshed | `scripts/database/schema-contract.json` |
| 6c | Inventory + fixtures floors 34→35 | `tests/architecture/MigrationInventoryTest.php`, `tests/run-schema-contract-fixtures.php` |
| 6d | Refund lane passes a REAL actor id (the staged buyer); the refund mode makes `actorId` required | `tests/mysql-concurrency/RefundConcurrencyTest.php`, `tests/mysql-concurrency/support/settle_child.php` |
| 6e | Teardown list carries the finance chain in FK-safe order | `tests/_support/Mysql/MysqlConcurrencyTestCase.php` |

First remediation push (`5ce5787`, run `51433194642` matrix green / `51433194636` main CI
**one failure left**): twelve of thirteen concurrency lanes green — the three refund
lanes, all five settlement lanes, the expiry trio and payout P2 all passed; the
migration gates, full Tests and Security all green on MySQL 8.4. The last failure —
P1 both children `requested` — surfaced the FOURTH root cause, this one in
product code:

4. **InnoDB REPEATABLE READ snapshot poisoning in the payout boundary.**
   `RequestPayout` (and `ProcessPayout`) ran `findOrCreateCreatorAccount`
   — a PLAIN SELECT — as the boundary's first statement, then locked the
   anchor row with `lockForUpdate`. The plain read establishes the
   transaction's read view BEFORE the lock is acquired: the loser blocks
   on the winner's anchor lock, the winner commits its reservation, the
   loser acquires the lock — but its subsequent consistent reads (the
   payable SUM and the active-reservations SUM) re-read the PRE-LOCK
   snapshot and never see the winner's committed row. Both children
   computed `available = 9000 − 0`, both inserted: over-reservation. The
   refund/settlement lanes never tripped this because their closures'
   first statement IS the locking read — the locking read reads the
   latest committed state and does not establish the snapshot, so the
   SUMs after it read current data under the lock.

   Fix: `LedgerAccountRepositoryInterface::lockCreatorAccountForUpdate(
   creatorId, currency)` — the IDENTITY locking read (the unique-index
   equality lookup with `FOR UPDATE`), called as the FIRST statement of
   both boundaries; null = the cold-create branch (findOrCreate
   fallback, gap-lock-covered). Database + in-memory implementations;
   the stale-snapshot hazard + the ordering contract live in the
   interface docblock. The P1 MySQL lane is the evidence lane.

Local gate (unchanged recipe): full `Tests` + `Security` on SQLite,
contract fixtures, `schema-contract.php --check-only`. Push per the
batch rule, then MONITOR the Actions run to completion (the three red
runs are the cost of skipping that half of the rule) and only then
record the CI evidence + close the wave.

### Checklist status (2026-12-24, CLOSED — batches 1-6; F-01 green @ 671e457, the four product batches' main-CI runs red on the MySQL-only lane, F-06 remediation 5ce5787 + dcbc541, FINAL runs 51435157849 + matrix 51435158136 both GREEN)

- [x] F-01: payment initiation checks and confirms durable local transaction outcome before normal success is returned (two-phase AtomicTransaction; no instruction without a confirmed commit).
- [x] F-01: ambiguous provider/local outcomes can be reconciled idempotently (recovery re-read by the stable idempotency key + one re-run + typed `PaymentInitiationAmbiguous`; adapter key-dedup).
- [x] F-02: order expiry and capture/settlement serialize against canonical order/payment state (documented lock order; mid-race catch-re-read routing).
- [x] F-02: late provider success after expiry has an explicit durable recovery outcome (`payment_late_recoveries` + `spark payment:late-recovery` disposition; never a normal settlement).
- [x] F-03: coupon funding source is explicit and persisted/snapshotted (`funding_source: 'platform'` on every evaluation snapshot; confirm-time refusal otherwise).
- [x] F-03: all discount minor units are allocated and represented in balanced ledger movements (`promotion_expense` subsidy leg; reconciliation equation tested to the captured amount).
- [x] F-03: refund reversals use the original discount allocation (captured-total normalization; full refund reverses payable + subsidy exactly; partial pro-rata).
- [x] F-04: refund cap counts completed refunds plus active reservations under a common lock (the payment-transaction anchor; requested|approved|processed count).
- [x] F-04: concurrent refund test proves the cap cannot be exceeded (RefundConcurrencyTest R1/R2/R3, MySQL-only env-gated).
- [x] F-05: payout amount is reserved per creator/currency at request time (available = payable − active reservations inside the anchor-locked boundary).
- [x] F-05: concurrent payout request test proves payable cannot be over-reserved (PayoutConcurrencyTest P1/P2).
- [x] All required outbox/audit writes are atomic or recoverable and idempotent (every boundary rides AtomicTransaction; the late-recovery + initiation phases included).
- [x] MySQL 8.4 test matrix passes — FINAL GREEN: main CI run `51435157849` @ `dcbc541` (Tests 1458/5789 + Security 249/790 + **MysqlConcurrency 13/683** + migration gate chain + vite build); the four product batches' runs (51421896851 / 51424158515 / 51426270169 / 51428563098) were red on the MySQL-only lane and were closed by the F-06 commits — the full REA + run IDs in PROGRESS + this plan's batch-6 section.
- [x] MariaDB 11.4 test matrix passes — Schema Contract Matrix run `51435158136` @ `dcbc541` success (also green at every earlier SHA of the wave; no engine-specific SQL introduced).
- [x] Existing schema-contract and CI workflows remain green (fixtures + `--check-only` + gate floors + inventory/fixtures counts updated with the second migration, 34→35).
- [x] Migrations/backfills and rollback notes reviewed (`CreatePaymentLateRecoveries` is a forward migration with a safe `down()`; no backfill — a new table; `WidenLedgerEntryDirection` is a metadata-only widening with a fail-loud narrowing `down()` — F-06).
- [x] Logs/reconciliation queries are available for ambiguous and exceptional states (§7 mapping in ADR-0031; `payment:late-recovery` lists open cases).
- [x] Implementation PRs include test evidence and a concise before/after invariant summary (each batch's commit message carries the REA finding + remediation + lanes; ADR-0031 carries the before/after).
