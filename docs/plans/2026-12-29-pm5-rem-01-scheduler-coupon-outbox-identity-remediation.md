# Batch Plan — PM5-REM-01: the PM-AUD-05 remediation — the scheduler path, the coupon claim, the email recipients, the creator group grant, the claim-before-place ordering

**Date:** 2026-12-29 · **Author:** agent (Principal Software Architect / Lead QA Engineer)
**Work order:** the user's "lanjut" — the recorded sequencing's remediation batch after PM-AUD-05 (deliverable §7.1; master inventory §10.8). **Zero migration paths** (a push touching `modules/**/Infrastructure/Repositories/**` auto-triggers the Schema Contract Matrix; the reviewed contract is expected to be unchanged).
**Baseline:** `1448561` (the PM-AUD-05 closure commit; code identical to the GREEN `4872706`).
**Mandate:** every RED and every GREEN is OBSERVED LOCALLY FIRST — targeted, then the full three suites (Tests · Security · MysqlConcurrency on the user-space MySQL 8.4.10) — before any push; CI confirms.

## 1. Scope (findings → design → lanes)

| Finding | Design (shortest diff) | RED lanes |
|---|---|---|
| **PM5-NOT-01 (P0)** the scheduler cannot run | (a) the 21 module commands MOVE from `modules/<M>/Presentation/Commands/` to `modules/<M>/Commands/` (namespace `Modules\<M>\Commands`) — the console discovers `<psr4-root>/Commands/` only (`vendor/…/CLI/Commands.php:103`) and CI4 4.7.7 has NO `Config\Registrars` class (the audit's first option does not exist in this framework version — deviation recorded); every module already has its PSR-4 root (`app/Config/Autoload.php:24-`). (b) `app/Config/Events.php`: `Events::on('pre_command', …)` → `\Config\Services::registerModules()` — the same dual-entry discipline the two production guards use; `registerModules()` becomes idempotent (a static guard) because `pre_command` fires for EVERY command the Tasks runner executes in one process. (c) `docs/runbooks/SCHEDULER.md` corrected. | `tests/architecture/SparkCommandDiscoveryTest.php` (every command `app/Config/Tasks.php` schedules is listed by the REAL `spark list`) · `tests/mysql-concurrency/OutboxDrainSparkSmokeTest.php` (one staged row drained through the REAL `php spark outbox:process` → `processed` + the analytics row) |
| **PM5-PRO-01 (P0)** the coupon lock dies on MySQLi | `DatabaseCouponRepository::lockForUpdate` → `$this->model->builder()` (one token). | `tests/mysql-concurrency/CouponClaimMySqlTest.php` — the REAL `RecordCouponRedemption` on MySQL (serial: one row) + two child workers racing for the last slot (`coupon-claim` mode in `support/settle_child.php`): exactly one row, the loser `CouponExhausted` |
| **PM5-NOT-03 (P1)** two mapped emails can never send | The recipient is resolved at the SINK: `recipientIdFrom(payload) ?? orderBuyerId(payload.order_id)` through a Notification port (`OrderRecipientQueryInterface`) whose adapter reads Order's frozen `OrderSnapshotQueryInterface`. Deviation from the audit's checkpoint (adding `buyer_id` to the two events): the refund finalizer has no buyer in scope and is constructed in 7 test sites; the fallback fixes BOTH events (and any future order-derived event) in one place, with zero Payment edits. | `TemplateMappingTest` — every `MAP` entry with its REAL event class reaches `send()` |
| **PM5-IDN-01 (P1)** the creator group grant is lost after one failure | The grant moves INTO `DecideApplication`'s `AtomicTransaction` through `CreatorGroupGranterInterface` (an Infrastructure adapter over Identity's `GrantCreatorGroup`); the Identity `creator.application_approved` subscription is REMOVED (the event stays for email + analytics). Fail-closed by `AtomicTransaction`'s `transStatus` check (PROVEN in this batch's re-check: a failed statement inside the boundary throws `Transaction failed: a statement reported an error`). | `tests/feature/Modules/Creator/CreatorApprovalGroupGrantTest.php` — approve → `auth_groups_users` row + `identity.group_granted`; a throwing granter → nothing moves |
| **PM5-PRO-02 (P1)** a discounted order survives a claim refusal | The claim moves BEFORE payment initiation into the placement boundary: `AtomicTransaction::run` wraps (place + claim) — a refusal rolls the order back, so no orphan order and no provider session; the idempotent replay (`existsForOrder`) keeps a step-10 retry single-counted. `PlaceOrder`'s replay now COMPARES the stored order (buyer, currency, subtotal, discount, total) with the request → typed `OrderIdempotencyConflict` (also closes a cross-buyer key-collision leak); the confirm controller maps it to a restart message. | `ConfirmCheckoutCouponTest` — a claim refusal places NO order and initiates NO payment · `PlaceOrderTest` — a replay with a different total / buyer is refused typed |
| **PM5-IDN-02** registration swallows a failed grant | **WITHDRAWN on execution** (append-only correction in the deliverable): `RegisterUser` runs in `DatabaseProvider::transact()`, which checks `transStatus()` before commit — a failed `auth_groups_users` insert answered `RuntimeException: Transaction failed: a statement reported an error.` with 0 users rows. The audit's reading missed the helper's check. No change. | — |

## 2. Order of work (RED → GREEN, both observed locally first)

1. RED: the six lanes above + the `coupon-claim` child mode; targeted `--filter` observation of every failure; the full three suites (every failure an intended lane, zero collateral); commit `test(pm5-rem-01): RED — …`; push; CI RED.
2. GREEN: the designs of §1 in the order NOT-01 → PRO-01 → NOT-03 → IDN-01 → PRO-02; targeted observation; the mutation acceptance where the audit named one (the two wirings PM-AUD-05 removed now have lanes: the smoke lane for the drain, the grant lane for the group); the full three suites; commit `fix(pm5-rem-01): GREEN — …`; push; CI + the auto-triggered Schema Contract Matrix (contract unchanged) + Docs Audit Sync.
3. Closure: the deliverable's §10 (incl. the IDN-02 withdrawal), master inventory §10.9, SDD_LEDGER / PROGRESS / MEMORY rows, this plan's push record.

## 3. Acceptance criteria

1. `php spark outbox:process 5` drains a staged row on the local MySQL (exit 0, `processed`, one analytics row) — the runbook's cron lines work through the real entry.
2. The coupon claim executes on MySQL 8.4.10; two racing claims for the last slot land exactly one row.
3. Every mapped email reaches `send()` with its real payload.
4. An approved creator holds the `creator` group in the same transaction as the decision; a failing grant fails the decision.
5. A claim refusal leaves no order and no provider session; a mismatched placement replay is refused typed.
6. Zero migration paths; HARN-01..08 frozen; no credentials; HARN-09 runtime stays OPEN/owner-blocked; the owner notes untouched.

## 4. Push record (append-only) + deviations, recorded honestly

__PUSH_RECORD__
