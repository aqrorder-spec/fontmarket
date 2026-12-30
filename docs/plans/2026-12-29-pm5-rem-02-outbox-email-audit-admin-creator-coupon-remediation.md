# Batch Plan — PM5-REM-02: the PM-AUD-05 remainder — the outbox email semantics, the audit writer, the admin gate, Creator's application anchor + lanes, the coupon rules

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** close every PM-AUD-05 finding PM5-REM-01 left open — NOT-02 (P1), PRO-03 (c)/(d) (P2), ADM-01/02/04, CRE-01/02, PRO-04 (P3) — under the local RED-first mandate, with at most ONE schema path (the Creator open-application anchor).

**Architecture:** the outbox stays at-least-once; the email subscriber becomes an idempotent consumer (dedupe on a prior `sent` attempt) that lets a transport failure reach the processor's budget, and the processor fences its terminal writes with its own lease. A privileged mutation = permission + audit + ONE `AtomicTransaction` boundary; the audit writer never produces a row MySQL strict mode rejects. Denials carry 403 semantics in the exception itself. Creator's duplicate-application race gets a DB anchor; the coupon rules stop rewriting `is_active` and re-validate the locked row at claim time.

**Tech Stack:** PHP 8.4.28 (user-space) · CodeIgniter 4.7.7 · MySQL 8.4.10 (local, 127.0.0.1:3307) / MariaDB 11.4 (CI Matrix) · SQLite 3.45.1 (the unit lane) · PHPUnit 10.5.67.

**Spec:** [PM-AUD-05](../../audit/PER-MODULE/PM-AUD-05-IDENTITY-CREATOR-PROMOTION-NOTIFICATION-ADMIN.md) §1.2 (NOT-02), §3.3 (CRE-01/02), §4.3 (PRO-03 c/d, PRO-04), §5.3–§5.6 (ADM-01..04), §7.2 (the batch definition); [master inventory](../../audit/MODULE-28-MASTER-INVENTORY.md) §10.8/§10.9. Every file:line in §1 was RE-READ at HEAD `dba0374` on 2026-12-29 (REM-01 moved the commands to `modules/<M>/Commands/`; `OutboxProcessor` stayed in `Application/`; the reason leak is at `CheckoutController:225` now).

## Global Constraints

- **LOCAL RED-FIRST MANDATE (the user's standing rule, verbatim intent):** every RED and every GREEN is OBSERVED LOCALLY FIRST — targeted `--filter`, then the full three suites (`Tests`, `Security`, `MysqlConcurrency`) — before any push; CI is confirmation only; a missing toolchain is installed user-space.
- Runbook: `export PATH=/home/vibe-dev/.local/bin:$PATH PHPRC=/home/vibe-dev/.local/php84/etc` in every shell; never two phpunit processes at once; long runs detached (`setsid nohup …`); never edit the tree while a suite runs; MySQL lanes need `FONTMARKET_MYSQL_HOST=127.0.0.1 FONTMARKET_MYSQL_PORT=3307 FONTMARKET_MYSQL_DB=fontmarket_local FONTMARKET_MYSQL_USER=root FONTMARKET_MYSQL_PASSWORD=`.
- Zero credentials in files; HARN-01..08 frozen surfaces untouched; HARN-09 runtime OPEN/owner-blocked; DEC register items never invented; owner notes recorded OPEN, never decided.
- Transaction boundaries through `Common\Tx\AtomicTransaction::run(string $context, Closure $effects)` — never bare `transBegin()/transCommit()` in new or touched code (TXN-001).
- Raw SQL in tests uses `db()->prefixTable()` (the `tests` group carries `DBPrefix 'db_'`).
- Severity vocabulary of PM-AUD-05; dispositions recorded append-only in the deliverable's §11 and the inventory's §10.10.
- The mutation probe is the acceptance for every wiring this batch adds (a lane that survives its own fix's removal proves nothing).

## Review Focus

1. **A drain slower than its 300 s lease.** A second drain re-claims the row; the stale drain's `reschedule` must not resurrect it — Task 2 (`testAStaleLeaseCannotResurrectAProcessedRow`, MySQL).
2. **Retry fan-out.** An email transport failure on `finance.refund_processed` re-dispatches Finance's subscriber; the adjustment must stay single — Task 1 (`testAFinanceRefundAdjustmentIsBookedOnceAcrossAnEmailRetry`).
3. **An audit context of exactly 4096 bytes**, and one whose multibyte character straddles byte 4096 — Task 4 (`testAContextAtTheByteBudgetIsStoredWhole`, `testAnOversizedContextIsTruncatedOnACharacterBoundaryAsDecodableJson`).
4. **A non-admin posting `discount_type=garbage` or `usage_limit_global=0`** to the coupon admin — refused with an error, never 500, never "unlimited" — Task 6.
5. **A first-time applicant's two concurrent submits** — exactly one row, the loser's refusal TYPED (never a deadlock/500) — Task 7 (`testTwoConnectionsSubmittingAtOnceLeaveOneRow`, MySQL).

---

## 1. Scope (findings → design → lanes)

| Finding | Design (decided here) | Lanes (RED) |
|---|---|---|
| **PM5-NOT-02 (P1)** neither exactly-once in retry nor in dedupe | **Zero-schema.** (a) `DispatchEmailNotification`: a prior `sent` attempt for the outbox row → return without sending (dedupe on `NotificationAttemptRepositoryInterface::hasSent()`); a transport failure records `failed` and THROWS the typed `EmailTransportFailed` so the processor's budget (5 attempts, backoff) applies — Finance's subscribers already run under this "no swallow" posture (PD-01, plan 2026-12-25); every co-subscriber is idempotent (`RecordRefundAdjustment` per (refund_ref, kind); Analytics per `event_id`; License/Search never share a MAP event). (b) `OutboxProcessor`: the three terminal writes carry `WHERE status = 'processing' AND next_attempt_at = <the claimant's lease>` (fencing) and answer `bool`; `markProcessed` runs OUTSIDE the dispatch `try` — a DB failure there aborts the drain loudly and the row recovers by lease (the dedupe makes that safe). The UNIQUE anchor stays the upgrade path if a lease-overrun double send is ever PROVEN reachable (SMTPTimeout 5 s × batch 50 = 250 s < the 300 s lease today). Docblock drift corrected (`OutboxProcessor:30`, `DatabaseOutbox:22`). | `DispatchEmailTest` +2 · NEW `OutboxRetryThroughEmailSubscriberTest` (model: `OutboxRetryThroughFinanceSubscriberTest`) ×2 · `OutboxProcessorTest` +2 · NEW `tests/mysql-concurrency/OutboxRedeliveryMySqlTest.php` ×2 |
| **PM5-PRO-03 (c)** `UpdateCoupon` rewrites `is_active` from a stale read | `Coupon::toRulesUpdateRow()` returns the rule columns only (no `is_active` — the flag belongs to `SetCouponActive` alone). | NEW `tests/unit/Modules/Promotion/UpdateCouponRulesTest.php` ×1 |
| **PM5-PRO-03 (d)** the claim re-checks null + two limits only | `RecordCouponRedemption` re-validates the LOCKED row: `isActive` and `withinWindow(clock)` → `CouponExhausted::inactive()` / `::outOfWindow()` (new factories; `ConfirmCheckout` already maps every `CouponExhausted` to `CouponNoLongerValid`). The recorder gains a `Clock`. | `CouponClaimTest` +2 · `CouponClaimMySqlTest` +1 |
| **PM5-ADM-02 (P3)** byte `substr` splits a multibyte char; MySQL strict rejects the row | `DatabaseAuditWriter::encodeContext`: an oversized context is stored as DECODABLE JSON — `{"_truncated": true, "preview": <mb_strcut prefix>}` — shrinking the preview until the whole envelope fits `AdminRules::MAX_CONTEXT_BYTES`; at or under the budget nothing changes. | `DatabaseAuditWriterTest` +2 · NEW `tests/mysql-concurrency/AuditWriterMySqlTest.php` ×1 |
| **PM5-ADM-01 (P3)** six privileged mutations commit before their audit row | `AtomicTransaction::run` around insert/update/CAS + audit in License `CreateTemplate`, `UpdateTemplate`, `DeactivateTemplate`; Finance `ApprovePayout`; Settings `SettingsService::update` (the cache bump stays AFTER the boundary returns); Notification `TemplateCrud::upsert` — and `TemplateCrud::toggle` (the same shape in the same file, rides). | One failure-injection lane per class (a throwing `AuditWriterInterface`; the business row / CAS must not land) ×7 |
| **PM5-ADM-03 (P4)** denial on three admin routes is an uncaught exception → 500 | ONE class: `AuthorizationDeniedException` implements `CodeIgniter\Exceptions\HTTPExceptionInterface` and is constructed with code 403 — `Exceptions::determineCodes` reads `getCode()` (`vendor/…/Debug/Exceptions.php:472-:473`), so every present and future uncaught denial renders 403; the sibling catch arms are untouched. | NEW `tests/unit/Common/Authorization/AuthorizationDeniedStatusTest.php` ×2 · `AdminAccessTest` +3 (dashboard, audit, users — a logged-in buyer) |
| **PM5-PRO-04 (P3)** enumeration oracle + single-page admin + form before gate + `0` = unlimited + four bare commits | (a) `CheckoutController::applyCoupon` (:225): one buyer-safe message, the reason in the log lane; (b) `ratelimit:10,60` on `checkout-coupon-apply` (the confirm route's shape); (c) `PageRequest` on both admin coupon lists; (d) `store()`/`update()` check the permission BEFORE `readForm()`, and `DiscountType::from` runs inside the refusal-translating try; (e) `nullablePostInt` returns null only for an ABSENT/empty field — `0` and negatives reach the entity's `< 1` refusal and surface as a form error; (f) `AtomicTransaction` on `CreateCoupon`, `UpdateCoupon`, `SetCouponActive`, `ApplyCouponToCheckout`. | `CheckoutCouponFlowTest` +1 (the flash names no reason; the log does) · `tests/architecture/CouponApplyRateLimitTest.php` ×1 · `CouponsAdminTest` +4 (paging, gate-before-form, garbage type, `0`) · the four commands' lanes +1 each (audit failure → no business row) |
| **PM5-CRE-01 (P3, proven)** duplicate pending applications | **SCHEMA PATH (the only one).** `creator_applications.open_user_id BIGINT UNSIGNED NULL GENERATED ALWAYS AS (CASE WHEN status IN ('submitted','under_review') THEN user_id END) VIRTUAL` + `UNIQUE uk_creator_applications_open_user` — the "open" rule is the one `blocksNewSubmission()` already encodes (no new policy; the re-application policy stays OPEN). CI4 4.7.7's Forge has no generated-column support → raw SQL per engine, idempotent by introspection (the PM4-ANA-01 recipe); SQLite 3.31+ (lane: 3.45.1), MySQL 8 / MariaDB 11 support it. `SubmitApplication` moves to `AtomicTransaction` (the CRE-03 rider for this command); a duplicate on `creator_applications` is classified (`UniqueKeyViolation::onTable`), verified by re-read, and answered as the existing pending refusal — the loser never sees a database error. Fallback if the generated column proves non-portable on a Matrix engine: the locking-read variant (`findLatestByUserIdForUpdate`) — recorded as a deviation, never silently. | NEW `tests/mysql-concurrency/CreatorSubmitRaceTest.php` ×1 · `CreatorApplicationDecisionAuthzTest` +1 (the duplicate shape → typed refusal) · `MigrationInventoryTest` 42 → 43 · contract + fixtures resync |
| **PM5-CRE-02 (P3, evidence gap)** the CAS refusal arm + the MySQL lock branch + zero HTTP lanes | (a) a Holding repository lane that answers the CAS with `false` after a real `lockForUpdate` → `InvalidTransitionException`, nothing written (the `:219` lane's misdescribing comment corrected); (b) a real-MySQL lock lane + a two-decider race; (c) HTTP lanes over the 9 Creator routes (+ the admin decision POST, shared with ADM-04). | `CreatorApplicationDecisionAuthzTest` +1 · NEW `tests/mysql-concurrency/CreatorDecisionRaceMySqlTest.php` ×2 · NEW `tests/feature/Modules/Creator/CreatorRoutesAccessTest.php` (provider over the routes) |
| **PM5-ADM-04 (P3, evidence gap)** no property lane; three commands callable without a permission; two lists fetch before gating | (a) the permission moves INTO `ProcessPayout::handle(ActorContext $actor, int $id, ?string $providerRef)`, `SettingsService::update(ActorContext $actor, string $key, mixed $value, string $reason)`, `TemplateCrud::upsert(ActorContext $actor, …)`; the controllers drop their duplicate checks; (b) NEW `tests/architecture/AdminMutationGateTest.php` — BEHAVIORAL over `service('routes')->getRoutes(true)`: every `/admin` POST route × {guest → login redirect; logged-in buyer → either a response with status ∈ {302, 403, 404} OR the harness-rethrown `HTTPExceptionInterface` exception with code 403 (what production renders as 403) — never any other exception, never a 2xx mutation, `audit_logs` count unchanged}, plus every `/admin` GET route × {buyer → status ∈ {302, 403} or that same rethrown 403} — a new admin route joins the lane by itself; plus the LEXICAL half: a `ROUTE => gate file` table (the 29 mutations) asserting `requirePermission(` in the gate file and `->record(` in the audited command; (c) `AdminTaxonomyController` / `AdminCollectionsController` fetch only when `canManage`. | `AdminMutationGateTest` ×2 · the three commands' lanes +1 each (a buyer actor → refused, nothing written) |

**Out of scope, recorded OPEN (owner notes — never decided here):** PRO-03 (a) the coupon currency column, (b) eligibility ≠ scope, (e) slot release + the apply-route rate policy beyond (b); CRE-01's re-application policy; CRE-04 (payout re-auth, AAD, key guard); IDN-03; NOT-04 (dead-letter tooling, retention); NOT-05 (the email SUBSCRIPTION wiring lane — recommended as a rider of the next Notification batch).

## 2. Tasks (GREEN order — each ends in its own observable deliverable)

Phase discipline (the house shape): **Phase A** = every task's Steps 1–2, ONE RED commit (`test(pm5-rem-02): RED — …`), observed locally on the full three suites, pushed. **Phase B** = per task Steps 3–5 with LOCAL commits, the full three suites once at the end, ONE push of all GREEN commits (`fix(pm5-rem-02): GREEN — …` on the last), CI + the Schema Contract Matrix (Task 7) + Docs Audit Sync.

### Task 1: NOT-02 (a) — the email subscriber dedupes and rethrows typed

**Files:**
- Modify: `modules/Notification/Domain/Contracts/NotificationAttemptRepositoryInterface.php`
- Modify: `modules/Notification/Infrastructure/Repositories/NotificationAttemptRepository.php`
- Modify: `tests/_support/Notification/InMemoryAttemptRepository.php`
- Create: `modules/Notification/Domain/Exceptions/EmailTransportFailed.php`
- Modify: `modules/Notification/Application/Commands/DispatchEmailNotification.php` (class docblock "NEVER re-thrown" corrected)
- Test: `tests/unit/Modules/Notification/DispatchEmailTest.php`, `tests/unit/Modules/Notification/OutboxRetryThroughEmailSubscriberTest.php`

**Interfaces:**
- Produces: `NotificationAttemptRepositoryInterface::hasSent(int $outboxEventId): bool` (a `sent` row for that outbox row and channel `email`); `final class EmailTransportFailed extends RuntimeException { public static function forEvent(int $outboxEventId, Throwable $cause): self }` (message = the truncated transport message, `previous` = cause).
- Consumes: nothing new.

- [x] **Step 1: Write the failing lanes** — `testARedeliveredRowWithASentAttemptSendsNothing` (a pre-seeded `sent` attempt for outbox id 5 → `handle()` → sender count 0, attempts count unchanged 1); `testATransportFailureRecordsTheAttemptAndThrowsTyped` (sender throws → one `failed` row, then `EmailTransportFailed` with the previous exception); `testATransportFailureRetriesWithBackoffThenSendsOnce` (processor + `InMemoryOutboxEventRepository`, sender fails once then succeeds → after two drains: attempts = 1 `failed` + 1 `sent`, row `processed`, second drain returns 1); `testAFinanceRefundAdjustmentIsBookedOnceAcrossAnEmailRetry` (a counting subscriber on `finance.refund_processed` standing in for Finance's idempotent arm → count 1 after the retry).
- [x] **Step 2: Run** `php vendor/bin/phpunit --filter 'DispatchEmailTest|OutboxRetryThroughEmailSubscriberTest'` → 4 failures, every other lane green.
- [x] **Step 3: Implement** — `hasSent` on the three repositories; `EmailTransportFailed::forEvent`; in `handle()` right after the replayed guard: `if ($this->attempts->hasSent($event->outboxEventId)) { log_message('info', …); return; }`; in the transport `catch`: `$this->record(… Failed …); throw EmailTransportFailed::forEvent($event->outboxEventId, $failure);`.
- [x] **Step 4: Run** the same filter → OK.
- [x] **Step 5: Commit** `fix(pm5-rem-02): the email subscriber dedupes on a sent attempt and lets a transport failure reach the budget`.

### Task 2: NOT-02 (b) — the processor fences its terminal writes

**Files:**
- Modify: `modules/Notification/Domain/Contracts/OutboxEventRepositoryInterface.php`
- Modify: `modules/Notification/Infrastructure/Repositories/OutboxEventRepository.php` (`mutate()` + the three writers; `DatabaseOutbox.php:22` docblock)
- Modify: `tests/_support/Notification/InMemoryOutboxEventRepository.php`
- Modify: `modules/Notification/Application/OutboxProcessor.php` (`:30` docblock, `process()`, `handleFailure()`)
- Test: `tests/unit/Modules/Notification/OutboxProcessorTest.php`, `tests/unit/Modules/Finance/OutboxRetryThroughFinanceSubscriberTest.php` ( adapts to the signatures), `tests/mysql-concurrency/OutboxRedeliveryMySqlTest.php`

**Interfaces:**
- Produces: `markProcessed(int $id, DateTimeImmutable $lease): bool`; `markFailed(int $id, int $attempts, string $lastError, DateTimeImmutable $lease): bool`; `reschedule(int $id, int $attempts, DateTimeImmutable $nextAttemptAt, string $lastError, DateTimeImmutable $lease): bool` — `true` iff a row moved under `WHERE id = ? AND status = 'processing' AND next_attempt_at = ?`; a missing row still throws `OutboxRowNotFound` (the explicit existence read stays).
- Consumes: Task 1's rethrow (a throwing handler reaches `handleFailure`).

- [x] **Step 1: Write the failing lanes** — `testAStaleDrainsTerminalWritesAreFencedOut` (claim under L1 → clock past L1 → re-claim under L2 → `markProcessed($id, L1) === false`, row still `processing` under L2; `reschedule(…, L1) === false`); `testAMarkProcessedFailureAbortsTheDrainLoudly` (the fake throws on `markProcessed` → `process()` throws, `handleFailure` never ran — attempts unchanged); MySQL `testTwoDrainsOverOneSentRowSendOnce` (a staged `order.created` row, the real handler with a spy sender → two `process()` passes → sender 1, one `sent` attempt, `processed`); MySQL `testAStaleLeaseCannotResurrectAProcessedRow`.
- [x] **Step 2: Run** unit filter + `--testsuite MysqlConcurrency --filter OutboxRedeliveryMySqlTest` → 4 failures.
- [x] **Step 3: Implement** — the predicate in `mutate()`; `process()`: `try { dispatch } catch (Throwable $failure) { $this->handleFailure($id, …, $leaseUntil, $failure); continue; }` then `if (! $this->events->markProcessed($id, $leaseUntil)) { log_message('warning', '[outbox] row {id} fenced: a newer claim owns it', …); continue; } $processed++;`.
- [x] **Step 4: Run** → OK (incl. the Finance retry lanes).
- [x] **Step 5: Commit** `fix(pm5-rem-02): the outbox processor fences its terminal writes with its own lease`.

### Task 3: PRO-03 (c)/(d) — coupon rules never rewrite the flag; the claim re-validates the locked row

**Files:**
- Modify: `modules/Promotion/Domain/Entities/Coupon.php:278-:281` (`toRulesUpdateRow()` → the nine rule columns, no `is_active`)
- Modify: `modules/Promotion/Domain/Exceptions/CouponExhausted.php` (+ `inactive()`, `outOfWindow()`)
- Modify: `modules/Promotion/Application/Commands/RecordCouponRedemption.php` (+ `Clock` ctor param; the two re-checks right after the non-null `lockForUpdate`)
- Modify: `modules/Promotion/Config/Services.php` (the recorder factory passes `service('clock')`)
- Test: `tests/unit/Modules/Promotion/CouponClaimTest.php`, `tests/unit/Modules/Promotion/UpdateCouponRulesTest.php`, `tests/mysql-concurrency/CouponClaimMySqlTest.php`

- [x] **Step 1: Write the failing lanes** — `testARuleUpdateNeverRewritesTheActiveFlag` (assert `array_key_exists('is_active', $coupon->toRulesUpdateRow()) === false` and the update payload through a spy repository carries no `is_active`); `testTheClaimRefusesACouponDeactivatedAfterEvaluation`, `testTheClaimRefusesACouponWhoseWindowClosedAfterEvaluation` (`CouponExhausted::inactive()` / `::outOfWindow()`, no ledger insert); MySQL `testACouponDeactivatedBetweenEvaluationAndClaimIsRefusedOnTheLockedRow`.
- [x] **Step 2: Run** → 4 failures.
- [x] **Step 3: Implement** as the Files block states.
- [x] **Step 4: Run** → OK.
- [x] **Step 5: Commit** `fix(pm5-rem-02): coupon rule updates leave is_active alone; the claim re-validates the locked row`.

### Task 4: ADM-02 — a decodable truncation

**Files:**
- Modify: `modules/Admin/Infrastructure/Audit/DatabaseAuditWriter.php:106-:116`
- Modify: `modules/Admin/Config/AdminRules.php:25-:28` (docblock: no longer "a non-decodable JSON prefix")
- Test: `tests/unit/Modules/Admin/DatabaseAuditWriterTest.php`, `tests/mysql-concurrency/AuditWriterMySqlTest.php`

- [x] **Step 1: Write the failing lanes** — `testAContextAtTheByteBudgetIsStoredWhole` (strlen == 4096 → stored verbatim, no marker); `testAnOversizedContextIsTruncatedOnACharacterBoundaryAsDecodableJson` (the `é` straddling byte 4096 → `mb_check_encoding($stored, 'UTF-8')`, `json_decode($stored, true)['_truncated'] === true`, `strlen($stored) <= 4096`); MySQL `testAStraddlingContextLandsOnMysqlStrictMode`.
- [x] **Step 2: Run** → 3 failures (the MySQL one with `Incorrect string value`).
- [x] **Step 3: Implement** — the envelope `['_truncated' => true, 'preview' => mb_strcut($json, 0, $n)]`, `$n` from the budget down by 64 bytes while `strlen(json_encode($envelope, same flags)) > MAX_CONTEXT_BYTES`.
- [x] **Step 4: Run** → OK.
- [x] **Step 5: Commit** `fix(pm5-rem-02): the audit context truncation stays decodable and multibyte-safe`.

### Task 5: ADM-01 — the privileged mutations and their audit rows share one boundary

**Files:**
- Modify: `modules/License/Application/CreateTemplate.php:78-:93`, `modules/License/Application/UpdateTemplate.php:74-:91`, `modules/License/Application/DeactivateTemplate.php:46-:48`
- Modify: `modules/Finance/Application/Commands/ApprovePayout.php` (CAS → `:79`)
- Modify: `modules/Settings/Application/SettingsService.php:107-:122`
- Modify: `modules/Notification/Application/Commands/TemplateCrud.php:51-:85` (+ `toggle` → `:114`)
- Test: NEW `tests/unit/Modules/License/TemplateCommandsBoundaryTest.php` (the three License commands — none has a command lane today), NEW `tests/unit/Modules/Finance/ApprovePayoutBoundaryTest.php`, `tests/unit/Modules/Settings/SettingsServiceTest.php` (+1), NEW `tests/unit/Modules/Notification/TemplateCrudBoundaryTest.php` (upsert + toggle) — each lane `testAFailedAuditRowRollsTheMutationBack` (a throwing `AuditWriterInterface` injected; the template row absent / the payout still `requested` / the setting unchanged and the cache not bumped)

- [x] **Step 1: Write the 7 failing lanes** (each: the audit writer throws → the command throws the SAME exception → the business row did not land).
- [x] **Step 2: Run** → 7 failures.
- [x] **Step 3: Implement** — `AtomicTransaction::run('<module>.<command>#<id>', static fn () => …)` around the business write + the audit write; the Settings cache bump after `run()` returns.
- [x] **Step 4: Run** → OK.
- [x] **Step 5: Commit** `fix(pm5-rem-02): seven privileged mutations commit with their audit row or not at all`.

### Task 6: PRO-04 — the coupon surface: no oracle, paged, gated before parsed, honest zeros, atomic

**Files:**
- Modify: `modules/Checkout/Presentation/CheckoutController.php:225`; `modules/Checkout/Config/Routes.php:50`
- Modify: `modules/Promotion/Presentation/AdminCouponsController.php` (`:58`, `:79`, `:118`, `:182-:186`, `:262`, `:277-:287`)
- Modify: `modules/Promotion/Application/Commands/CreateCoupon.php:75-:92`, `UpdateCoupon.php:87-:104`, `SetCouponActive.php:46-:61`, `modules/Checkout/Application/Commands/ApplyCouponToCheckout.php:90-:101`
- Test: `tests/feature/Modules/Checkout/CheckoutCouponFlowTest.php` (+1), NEW `tests/architecture/CouponApplyRateLimitTest.php`, `tests/feature/Modules/Promotion/CouponsAdminTest.php` (+4), NEW `tests/unit/Modules/Promotion/CouponCommandsBoundaryTest.php` (CreateCoupon / UpdateCoupon / SetCouponActive, +1 each), `tests/unit/Modules/Checkout/CheckoutCouponCommandsTest.php` (+1, ApplyCouponToCheckout)

- [x] **Step 1: Write the failing lanes** — `testARefusedCouponNamesNoReasonToTheBuyer` (flash == 'This coupon code is not valid.'; the log line carries the reason); `testTheApplyRouteCarriesTheConfirmRoutesRateLimit` (reads `service('routes')` → the `ratelimit` filter on `checkout-coupon-apply`); admin: `testCouponsPagePastTwentyAreReachable`, `testAGarbageDiscountTypeFromANonAdminIsRefusedNotCrashed` (buyer actor → 302/403, no `\ValueError`), `testAZeroUsageLimitIsAnErrorNotUnlimited`; the four `testAFailedAuditRowRollsTheCommandBack`.
- [x] **Step 2: Run** → 8 failures.
- [x] **Step 3: Implement** as the Files block and §1 state.
- [x] **Step 4: Run** → OK.
- [x] **Step 5: Commit** `fix(pm5-rem-02): the coupon surface — one refusal vocabulary, paged admin lists, gate before parse, honest zeros, atomic commands`.

### Task 7: CRE-01 — the open-application anchor (THE schema path)

**Files:**
- Create: `modules/Creator/Database/Migrations/2026-12-29-140000_AddCreatorApplicationOpenAnchor.php`
- Modify: `modules/Creator/Application/SubmitApplication.php:90-:112` (`AtomicTransaction`; duplicate classification after the re-read)
- Modify: `scripts/database/schema-contract.json` + fixtures (the PM4-ANA-01 recipe in docs/MEMORY.md), `tests/architecture/MigrationInventoryTest.php:72` (43)
- Test: NEW `tests/mysql-concurrency/CreatorSubmitRaceTest.php`, `tests/feature/Modules/Creator/CreatorApplicationDecisionAuthzTest.php`

- [x] **Step 1: Write the failing lanes** — MySQL `testTwoConnectionsSubmittingAtOnceLeaveOneRow` (two children, a user with NO prior row → exactly one `submitted` row, one `creator.application_submitted` outbox row, one audit row; the loser's exception is the pending `RuntimeException`, never a database error); unit `testADuplicateApplicationShapeIsRefusedAsPending` (an in-memory repository whose insert throws the duplicate-key shape `UniqueKeyViolation` recognises → the pending refusal).
- [x] **Step 2: Run** → 2 failures (the MySQL one: 2 rows).
- [x] **Step 3: Implement** — the migration (MySQL/MariaDB: `ALTER TABLE … ADD COLUMN open_user_id BIGINT UNSIGNED NULL GENERATED ALWAYS AS (CASE WHEN status IN ('submitted','under_review') THEN user_id END) VIRTUAL`; SQLite: the same without the type's `UNSIGNED`; then `CREATE UNIQUE INDEX uk_creator_applications_open_user ON … (open_user_id)`; both guarded by introspection; `down()` drops index then column); the contract counts/fingerprints; `SubmitApplication` in `AtomicTransaction::run('creator_apply#' . $userId, …)`, `catch (DatabaseException | TransactionFailure)` → `UniqueKeyViolation::onTable($e, 'creator_applications')` → re-read → pending refusal, else rethrow.
- [x] **Step 4: Run** the MySQL lane on the local 8.4.10 + the unit lane → OK; then the Schema Contract Matrix recipe locally (the PM4 closure record) before the push.
- [x] **Step 5: Commit** `fix(pm5-rem-02): creator applications carry a DB anchor against duplicate pending rows`.

### Task 8: CRE-02 — the lanes Creator never had

**Files:**
- Modify: `tests/feature/Modules/Creator/CreatorApplicationDecisionAuthzTest.php` (`:219` comment; + the Holding lane)
- Create: `tests/mysql-concurrency/CreatorDecisionRaceMySqlTest.php`
- Create: `tests/feature/Modules/Creator/CreatorRoutesAccessTest.php`
- Modify: `tests/mysql-concurrency/support/settle_child.php` (+ `creator-submit` / `creator-decide` child modes — Task 7 uses `creator-submit`)

- [x] **Step 1: Write the failing lanes** — `testACompareAndSetMissWritesNothing` (a repository whose `update()` answers `false` after a real `lockForUpdate` → `InvalidTransitionException`, 0 history / outbox / audit / profile rows); MySQL `testLockForUpdateHoldsOnMysql` (second connection → lock wait timeout under `innodb_lock_wait_timeout = 2`), `testTwoDecidersRacingLeaveOneDecision` (approve × reject → one decision, one `creator.application_decided` outbox row, one audit row); HTTP provider over the 9 routes + the admin decision POST: guest → login redirect; buyer → refused; validation → redirect with errors; `SavePayoutProfile` success → `creator.payout_profile_saved` audit row present.
- [x] **Step 2: Run** → the CAS lane and the MySQL lock lane fail today ONLY if the arm/branch is missing — expected: the CAS lane PASSES at RED (the arm exists; the lane is the coverage), the lock lane PASSES, the HTTP lanes expose whatever the routes do (record the observed statuses verbatim in the push record). This task's RED is an EVIDENCE RED: the deliverable is the observation, not a failure count.
- [x] **Step 3: Implement** only what the lanes expose (each exposure is recorded; nothing speculative).
- [x] **Step 4: Run** → OK.
- [x] **Step 5: Commit** `test(pm5-rem-02): Creator's CAS arm, MySQL lock branch and HTTP surface finally have lanes`.

### Task 9: ADM-03 — a denial is 403 by construction

**Files:**
- Modify: `app/Common/Authorization/AuthorizationDeniedException.php` (implements `HTTPExceptionInterface`; both factories construct with code 403)
- Test: NEW `tests/unit/Common/Authorization/AuthorizationDeniedStatusTest.php`, `tests/feature/Modules/Admin/AdminAccessTest.php`

- [x] **Step 1: Write the failing lanes** — `testBothFactoriesCarryThe403Code` (`getCode() === 403`, `instanceof HTTPExceptionInterface`); `testTheProductionHandlerMapsADenialTo403` (`determineCodes` through a bound closure → `[403, EXIT_ERROR]`); `AdminAccessTest` +3 `testABuyerOnThe<Dashboard|Audit|Users>RouteIsDeniedWith403Semantics` (the harness rethrows what production renders — the audit's own observation at §5.5 — so the caught `AuthorizationDeniedException` must implement the interface with code 403; if the harness ever renders instead, the lane accepts a 403 response — never a 500, never anything else).
- [x] **Step 2: Run** → 5 failures (`getCode() === 0`).
- [x] **Step 3: Implement** — `new self($message, 403)`.
- [x] **Step 4: Run** → OK.
- [x] **Step 5: Commit** `fix(pm5-rem-02): an authorization denial carries 403 semantics in the exception`.

### Task 10: ADM-04 — the gate becomes a lane; the three commands own their permission

**Files:**
- Modify: `modules/Finance/Application/Commands/ProcessPayout.php:91` (`handle(ActorContext $actor, int $payoutRequestId, ?string $providerRef = null)` + `requirePermission(FINANCE_PAYOUTS_APPROVE)` first; the audit actor is THIS actor), `modules/Finance/Presentation/Admin/FinanceController.php:155-:168`
- Modify: `modules/Settings/Application/SettingsService.php:94` (`update(ActorContext $actor, string $key, mixed $value, string $reason)` + `ADMIN_SETTINGS_MANAGE`), `modules/Settings/Presentation/Admin/SettingsController.php`
- Modify: `modules/Notification/Application/Commands/TemplateCrud.php:37` (`upsert(ActorContext $actor, string $templateKey, string $name, string $subject, string $bodyHtml, bool $isActive = true): NotificationTemplate` with `NOTIFICATION_TEMPLATES_MANAGE` first; `toggleActive(ActorContext $actor, string $templateKey, bool $active)` likewise), `modules/Notification/Presentation/Admin/TemplatesController.php:81-:98`
- Modify: `modules/Catalog/Presentation/AdminTaxonomyController.php:44-:51`, `AdminCollectionsController.php:45-:52` (fetch only when `canManage`)
- Test: NEW `tests/architecture/AdminMutationGateTest.php`; NEW `tests/unit/Modules/Finance/ProcessPayoutPermissionTest.php`, `tests/unit/Modules/Settings/SettingsServiceTest.php` (+1), `tests/unit/Modules/Notification/TemplateCrudBoundaryTest.php` (+1) — a buyer actor → `AuthorizationDeniedException`, nothing written

**Interfaces:**
- Produces: `ProcessPayout::handle(ActorContext $actor, int $payoutRequestId, ?string $providerRef = null): void`; `SettingsService::update(ActorContext $actor, string $key, mixed $value, string $reason): void` (the audit's actor id = `$actor->userId`); `TemplateCrud::upsert(ActorContext $actor, string $templateKey, string $name, string $subject, string $bodyHtml, bool $isActive = true): NotificationTemplate`; `TemplateCrud::toggleActive(ActorContext $actor, string $templateKey, bool $active): NotificationTemplate`. The `actorId`-only parameters are GONE (a bare id carries no groups — the gate needs the context).
- Consumes: Task 9's 403-carrying exception (the behavioral lane's accepted outcome).

- [x] **Step 1: Write the failing lanes** — the BEHAVIORAL lane over every `/admin` POST route (guest → 302 login; buyer → no exception, status ∈ {302, 403, 404}, `audit_logs` count unchanged) — RED on the routes that 500 today (the two `readForm()`-before-gate coupon routes until Task 6 lands; whatever else the enumeration exposes, recorded verbatim); the LEXICAL lane (29 gate files: `requirePermission(` + `->record(`); the three command lanes (a buyer actor → `AuthorizationDeniedException`, nothing written) — RED because the signatures take no actor.
- [x] **Step 2: Run** → record the exposed routes verbatim in the push record.
- [x] **Step 3: Implement** as the Files block states.
- [x] **Step 4: Run** → OK; then the MUTATION ACCEPTANCE for the wiring: remove one `requirePermission` from a command → the behavioral lane goes RED; restore.
- [x] **Step 5: Commit** `fix(pm5-rem-02): every admin mutation is gated by a lane; three commands own their permission`.

## 3. Order of work

1. **RED:** Tasks 1–10 Step 1–2 → targeted observation of every failure (and every "evidence RED" observation recorded verbatim) → the full three suites → commit `test(pm5-rem-02): RED — …` → push → CI RED.
2. **GREEN:** Tasks 1 → 2 → 3 → 4 → 5 → 9 → 6 → 7 → 8 → 10 (ADM-02 before ADM-01 — it is the failure mode ADM-01's lanes inject; ADM-03 before ADM-04's HTTP enumeration; CRE-01's Matrix last among the code tasks; the gate lane last so it covers the moved checks) → local commits per task → the full three suites → ONE push → CI + Schema Contract Matrix (Task 7 — a deliberate contract change) + Docs Audit Sync.
3. **Closure:** the deliverable's §11, master inventory §10.10, SDD_LEDGER / PROGRESS / MEMORY rows, this plan's push record.

## 4. Acceptance criteria

1. A mapped email that fails at the transport is retried within the outbox budget and sent exactly once across redeliveries; a co-subscriber's effect stays single (MySQL lane).
2. A stale drain's terminal write moves no row (MySQL lane).
3. An oversized audit context lands on MySQL strict mode as decodable JSON; a failing audit row rolls its privileged mutation back (7 lanes).
4. A logged-in buyer on `/admin`, `/admin/audit`, `/admin/users` is denied with 403 semantics; every `/admin` POST route refuses a buyer without an exception and without a row change (one behavioral lane, self-enrolling).
5. Two concurrent creator submissions leave one row and a typed refusal for the loser; two deciders leave one decision (MySQL lanes); the CAS-miss arm writes nothing.
6. A coupon rule update never rewrites `is_active`; a deactivated or expired coupon is refused at claim time on the locked row.
7. The buyer never sees a refusal reason; the apply route is rate-limited; both admin coupon lists page; `0` is an error; the four coupon commands are atomic.
8. ONE schema path (`creator_applications.open_user_id` + UNIQUE), dispatched through the Schema Contract Matrix with the contract updated deliberately; HARN-01..08 frozen; no credentials; HARN-09 runtime OPEN/owner-blocked; the owner notes untouched.

## 5. Push record (append-only) + deviations, recorded honestly

__PUSH_RECORD__

> 2026-12-30 — EXECUTED AND CLOSED (the session picked the batch up mid-flight: the RED below + Tasks 1+2's GREEN `f22b658` were already on the box; Tasks 3–10 + the closures landed here).

__PUSH_RECORD__

- **RED push** `7c53430` — observed locally first on the full three suites (the record in the commit), then pushed; **CI 52613687754 RED (by design — the intended failure lanes)** + Docs Audit Sync 52614870353 SUCCESS.
- **GREEN push** `e68e05d` — ONE push of the ten task commits (`f22b658` Tasks 1+2, `e37d188` T3, `35a2a81` T4, `7f66fe7` T5, `6da50af` T9, `5937027` T6, `913f5c1` T7 — Task 8 resolved to ZERO new commits: its lanes were committed at RED and its evidence came back clean, recorded in the closure docs) + the full-suite fix `e68e05d-1` `test(…)` closing the transDepth leak (the pre-existing commit-failure lane; see the deviations). Observed locally first on the full three suites: **Tests 2338 / 10363 with 66 env-skips · Security 271 / 867 · MysqlConcurrency 66 / 2721** on the local MySQL 8.4.13. CI 52638812833 SUCCESS; Schema Contract Matrix 52638812698 FAILURE — the MariaDB leg rejected the migration's `VIRTUAL NULL` tail (a MySQL-only spelling; the post-migration gate caught the pending row).
- **CI-feedback fix** `559d725` — the NULL token dropped (the schema UNCHANGED: the contract fingerprint identical); CI 52640404308 SUCCESS; Matrix 52640404415 FAILURE — the parity leg: the generated column's EXPRESSION is spelled differently by engine (introducers + parentheses vs bare).
- **CI-feedback fix** `28938d5` — the parity comparator's third MariaDB normalizer `normalizeGenerationExpression` + the fixture pair; CI 52641079706 SUCCESS; Matrix 52641079755 FAILURE — the remaining drift was MySQL's backslash-ESCAPED quotes in the expression string.
- **CI-feedback fix** `c84ce43` — the backslash strip; **CI 52641991374 SUCCESS · Schema Contract Matrix 52641991360 SUCCESS (Contract on PHP 8.4 / MySQL 8.4, Contract on PHP 8.4 / MariaDB 11.4, parity — the contract DELIBERATELY changed: version 5, 43 files / 628 columns / 63 unique-index assertions) · Docs Audit Sync 52642174582 SUCCESS.**
- **Closure push (docs-only):** the deliverable's §11, master inventory §10.10, SDD_LEDGER / PROGRESS / MEMORY rows, this push record.

**Deviations from the plan, recorded honestly:** (1) the recycled-sandbox toolchain rebuild (PHP 8.4.29 via Debian debs — the spc static route was blocked by the exhausted anonymous api.github.com quota — and MySQL **8.4.13** where the plan's Tech Stack named 8.4.10; `max_connections` 200 for the full concurrency suite); (2) MariaDB's rejection of the `VIRTUAL NULL` spelling (the token dropped, the schema unchanged — no fallback path was needed); (3) the parity comparator gained the `normalizeGenerationExpression` normalizer (the plan's "Fallback if the generated column proves non-portable: the locking-read variant, recorded as a deviation" did not apply — the generated column stayed, only the SQL spelling and the metadata normalization changed); (4) the pre-existing `RetryRefundOperationTest` commit-failure lane's transDepth leak (the plan's Step 2 counts could not have seen it — it surfaced only in the full-suite run against the new boundary lanes; the lane's tearDown closes it); (5) the behavioral gate lane's three exposures became in-batch production fixes (the License validate-before-gate pair + the missing `use …SuspendProduct` import — the plan's Task 10 Step 2 said "record the exposed routes verbatim"; the record is the closures' ADM-04 disposition); (6) the boundary lanes' fixture holes (the registerModules idiom, the users staging, the settings timestamps — the PM4 lesson-5 pattern); (7) the rate-limit lane's route-table key is the TRANSLATED pattern and its collection is materialized fresh (the unit harness never routes a request); (8) Task 8's RED resolved to ZERO implementations (the plan's own "expected: the CAS lane PASSES at RED … This task's RED is an EVIDENCE RED" — the observation: everything the lanes probed was already correct); (9) the opening queue's three stale items (the `6b08565` re-verification, the HARN-11 T06 closure statement, the HOLD gate report) were verified as ALREADY closed in the ledgers by the intervening sessions — recorded in the MEMORY row, not re-executed.
