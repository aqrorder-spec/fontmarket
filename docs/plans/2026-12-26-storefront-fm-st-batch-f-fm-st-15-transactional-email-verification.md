# STOREFRONT Batch F — FM-ST-15 transactional email verification

> Remediation plan for STOREFRONT Batch F per the work order "STOREFRONT
> Batch F + HARN-09 Runtime Proof" (2026-12-26): the email-verification
> mutation sequence becomes ONE database transaction. Pipeline: this plan
> → the red TDD lanes (F15-T01..T06) with the red CI run as the
> first-executor evidence → the transactional fix → CI feedback if any →
> closure ledger (STOREFRONT-AUDIT.md + PROGRESS/MEMORY/SDD_LEDGER).
> Baseline `16adb7a4e1e603245868299908482e7471f0a2e6` / CI runs
> [51959069593](https://github.com/aqrorder-spec/fontmarket/actions/runs/51959069593)
> (CI, `success`) and
> [51959069587](https://github.com/aqrorder-spec/fontmarket/actions/runs/51959069587)
> (Harness HARN-09, `success` — the static-contract run; the separate
> HARN-09 work-order half, not this batch's diff).
>
> Provenance note: the re-audit of record (v1, imported in
> docs/audit/STOREFRONT/) stops at FM-ST-14; **FM-ST-15 is assigned by
> this work order** as the next sequential storefront finding. The
> closure row in STOREFRONT-AUDIT.md will cite the work order as the
> finding source — never the re-audit document.

## 1. The finding (re-verified first-hand at baseline 16adb7a4)

**Work order §Part A, FM-ST-15 (source-level consistency risk):**
`VerifyEmail::handle()` performs four persisted mutations with NO
enclosing transaction — the conditional token claim, the sibling sweep,
the profile stamp and the success audit. Failure injection is absent, so
a profile-persistence failure after the claim leaves the token consumed
while the profile stays unverified, and a missing profile row returns
SUCCESS with the token consumed (silent consumption).

**First-hand re-verification at HEAD `16adb7a4` (this session — every
claim re-checked in source, not assumed):**

- `modules/Identity/Application/Commands/VerifyEmail.php` — the exact
  sequence: `findByHash` → the `isUsable` policy gate → `markConsumed`
  (the atomic conditional UPDATE, but NOT inside a transaction) →
  `deletePending` (the sibling sweep) → `findByUserId`; **a missing
  profile row hits `log_message('error', …)` + `return true`** — the
  token is consumed, the profile is never verified (the work order's
  explicit "do not silently consume the token and return success"
  violation, live at HEAD); then the `emailVerifiedAt` stamp +
  `profiles->update()` and `audit->record('identity.email_verified')` —
  all unwrapped. The class docblock's own claim ("Single use, ATOMICALLY
  (audit AUTH-001, wave 3)") covers the claim alone, not the
  all-or-nothing unit around it.
- `modules/Identity/Config/Services.php::verifyEmail()` constructs the
  command with NO `DatabaseProvider` — the wiring gap versus the
  `ResetPassword` precedent (FM-ST-03, the same re-audit family).
- The transaction abstraction: `Modules\Identity\Infrastructure\
  DatabaseProvider::transact()` — transBegin → callback →
  `transStatus()` guard → transCommit; rollback + rethrow on any
  `Throwable`. The work order's implementation sketch maps onto this
  seam exactly.
- The audit boundary: `Common\Contracts\AuditWriterInterface` is
  documented "**Safe to call inside an open database transaction**", and
  `Modules\Admin\Infrastructure\Audit\DatabaseAuditWriter` inserts
  "through the repository, which inserts via the SHARED database
  connection: the insert joins the caller's open transaction, and if
  the business write rolls back, the audit row rolls back with it."
  Per the work order's audit-boundary rule (same connection → include
  inside the transaction), **the success audit belongs INSIDE the
  transaction**. (The ResetPassword after-commit audit is that command's
  own documented posture; the RegisterUser audit-after-commit precedent
  applies to commands whose audit deliberately follows the commit —
  here the work order's atomicity requirement and the shared-connection
  writer put the audit inside the boundary. Residual semantics: none —
  the audit is atomic with the state change on both SQLite and MySQL
  lanes.)
- The claim is already race-safe — `DatabaseIdentityTokenRepository::
  markConsumed()` carries `WHERE consumed_at IS NULL` and returns the
  affected-rows boolean. **The missing invariant is the all-or-nothing
  unit AROUND the claim**, not the claim itself; the concurrency lane
  F15-T06 is therefore a GUARD lane (it passes at the red phase and must
  keep passing after the refactor — recorded honestly, never claimed as
  red evidence).
- Schema floors audited (the standing PK/FK discipline — **no migration
  is required or added by this batch**; properties recorded only):
  `identity_tokens` — PK `id` BIGINT UNSIGNED autoincrement, UNIQUE
  `token_hash` CHAR(64), KEY `(user_id, purpose)`, FK `user_id →
  users.id` ON DELETE CASCADE, `consumed_at` DATETIME NULL (the
  conditional claim's WHERE column), `expires_at` DATETIME (inclusive
  bound, application-side). `user_profiles` — PK `id` BIGINT UNSIGNED,
  UNIQUE `user_id` (the 1:1), FK `user_id → users.id` ON DELETE CASCADE,
  `email_verified_at` DATETIME NULL. A user row without a profile is
  LEGAL database state (the FK runs profile → user only), so the
  missing-profile lane is constructible by deleting the profile row in
  the test — F15-T02 is a real seam, not a hypothetical.
- Test seams inventoried: the feature lanes run on the shared SQLite
  file (`Config\Database` aliases the default group onto `tests` under
  ENVIRONMENT=testing; `Tests\Support\TestCase` resets `transStatus` +
  enables `transException` per test on BOTH shared instances); the
  `MysqlConcurrency` suite (env-gated, CI's mysql:8.4 service) drives
  independent CI4-booted child processes through
  `tests/mysql-concurrency/support/settle_child.php` mode handlers; the
  DB-level rollback proof precedent over SQLite is
  `tests/integration/Modules/Payment/InitiatePaymentAtomicityTest.php`
  (model writes provably join the shared-connection transaction boundary
  on the SQLite lane — green in every CI run since the financial P0
  wave).

## 2. Spec invariant (the work order's §2 outcome matrix)

| Outcome | Token consumed | Pending siblings removed | Profile verified | Success audit |
|---|---|---|---|---|
| Successful verification | Yes | Yes | Yes | Exactly once |
| Invalid/expired/already-used token | No new mutation | No | No | No |
| Profile update throws/fails | No (rollback) | No (rollback) | No (rollback) | No |
| Two concurrent POSTs with same token | Exactly one winner | Winner's transaction only | Exactly once | Exactly once |

Supporting invariants locked by the same lanes: GET stays read-only
(zero state change — prefetch/scanner-proof); POST is the only consuming
action; every failure class renders the SAME buyer-safe generic
rejection (AUTH-001 style — no account/token existence signal, no
internal exception details); a missing profile row is a consistency
failure that rolls the claim back — never a silent success.

## 3. Design

### 3.1 `VerifyEmail::handle()` — one serialized transaction

The `ResetPassword`/FM-ST-03 shape, adapted to this command (the work
order's sketch, mapped onto the repo's real APIs):

1. `findByHash` + `isUsable` gate FIRST (purpose, single-use, expiry) —
   the common invalid classes never enter the mutation path.
2. ONE `DatabaseProvider::transact()`:
   - `markConsumed($token->id, $now)` is the FIRST write — the row-lock
     CLAIM. Zero affected rows → `return false` inside the callback:
     nothing else has been written, the wrapper commits an empty
     transaction (verified against `DatabaseProvider::transact()`: a
     zero-row conditional UPDATE does not flag `transStatus()`).
   - `deletePending($userId, PURPOSE_EMAIL_VERIFY)` — the winner's
     sweep, inside the same transaction (a rollback restores the
     siblings).
   - `findByUserId` — a MISSING profile throws `RuntimeException`
     inside the callback so the wrapper rolls the CLAIM back and the
     command returns the generic failure. This replaces the baseline's
     `return true` silent-consumption path.
   - The profile stamp + `update()` inside the transaction.
   - `audit->record('identity.email_verified', …)` INSIDE the
     transaction (the shared-connection writer rolls back with the state
     change — §1's audit-boundary finding).
3. The persistence exception ESCAPES the callback (never swallowed —
   the wrapper must roll back); caught OUTSIDE the transaction
   boundary → `log_message('error', …)` carrying the user id + the
   failure message ONLY (no raw token, no email address, no secrets) →
   `return false` → the controller's unchanged generic rejection.
4. The already-verified profile re-stamp is skipped (idempotence), the
   consumption + audit still land — matching the baseline semantics.

Constructor: `(tokens, profiles, database, audit, clock)` — the
ResetPassword ordering (repositories → DatabaseProvider → audit →
clock). Wiring: `Services::verifyEmail()` gains
`static::databaseProvider()`.

### 3.2 Unit-lane impact

`tests/unit/Modules/Identity/IdentityTokenPolicyTest.php` constructs
the command twice with the 4-arg form. Both sites gain the REAL
`DatabaseProvider` (the testing env resolves the default group onto the
shared SQLite connection; the InMemory domain assertions are unchanged —
the class docblock gains a one-line note that the command's mutation
phase is transactional now). No support-file additions: the profile
failure seam is an anonymous-class decorator delegating
`findByUserId`/`add` and throwing from `update()` only — the exact
persistence step the invariant guards.

### 3.3 Red-phase strategy (CI is the sole executor)

Local PHP is unavailable this session (the standing constraint since
the HARNESS batches — verified again this session: no `php` binary on
PATH), so the red evidence IS a CI run, per the work order's §3.3
"record exact command, exit code, and failure assertion":

1. Plan commit + the tests-only commit push (the tests authored against
   the baseline 4-arg constructor, so the failure is the ASSERTION
   failure, not a signature error).
2. The CI run executes `php vendor/bin/phpunit --testsuite Tests` → the
   two red lanes fail with the expected reasons:
   - F15-T01: the injected profile failure ESCAPES uncontrolled (the
     try/catch lane records the escaped `Throwable`) AND the token row
     is left consumed AND the sibling sweep already ran.
   - F15-T02: the missing-profile POST returns SUCCESS with the token
     consumed (the lane asserts the unconsumed claim).
   F15-T03/T04/T05 are guard lanes (expected green at the red phase —
   the success path, the GET prefetch safety and the generic
   invalid-token contract already hold at baseline) and F15-T06 rides
   the env-gated MySQL suite (it does not execute in the red run —
   the `Tests` step fails first; the lane is a guard, §1).
3. The green commit lands immediately after the red run is captured
   (the work order's "Do not commit a permanently failing test-only
   branch" — the red commit is temporary BY DESIGN; the fix follows in
   the same session).

## 4. TDD lanes

- **F15-T01** — `tests/feature/Modules/Identity/
  EmailVerificationAtomicityTest::
  testProfilePersistenceFailureRollsBackTheTokenClaim`: register
  (HTTP), take the emailed token, stage a sibling pending row; build
  the command directly (the established seam — the controller resolves
  the module service fresh, so the injection point is the command
  constructor) with a profile-repository decorator that throws from
  `update()`; assert: no escaped `Throwable`, `false` return,
  `identity_tokens.consumed_at` NULL (both rows), the sibling still
  pending, `user_profiles.email_verified_at` NULL, and ZERO
  `identity.email_verified` audit rows. Persisted-state assertions
  only — the transaction itself is never mocked.
- **F15-T02** — `testMissingProfileRollsBackTheClaim`: register, delete
  the profile row (legal DB state — §1), deliberate CSRF-protected POST;
  assert the redirect (the generic rejection), `consumed_at` NULL, no
  audit row.
- **F15-T03** — `testSuccessfulVerificationCommitsAllState`: valid
  token + staged sibling → POST → token consumed, sibling swept, profile
  stamped, exactly ONE audit row; repeat POST → the SAME frozen state,
  no second audit.
- **F15-T04** — `testGetPrefetchStaysSideEffectFree`: double-GET leaves
  the token and profile untouched; the POST afterwards still verifies.
- **F15-T05** — `testInvalidTokenResponsesRemainIndistinguishable`:
  garbage, expired, wrong-purpose, superseded (row deleted by the
  issue-path sweep) and already-consumed candidates → every POST
  redirects to the ONE target, the profile stays unverified, the
  registered token stays pending, and exactly the ONE pre-staged
  consumed row exists (no NEW consumption anywhere).
- **F15-T06** — `tests/mysql-concurrency/VerifyEmailConcurrencyTest`
  + the new `verify` mode in `support/settle_child.php`: stage the
  user + profile through the REAL `RegisterUser` seam, stage the token
  row directly, spawn TWO independent CI4-booted child processes racing
  the SAME token through the REAL `IdentityServices::verifyEmail()` —
  assert exactly one `verified === true`, the row consumed once, the
  profile stamped, exactly ONE `identity.email_verified` audit row; the
  FK-safe teardown rides the suite's existing cleaner. Invariant
  assertions only — no timing, no sleeps (the F01 lesson).

`phpunit.xml` is untouched: the `Tests` suite already sweeps the
feature directory and `MysqlConcurrency` already sweeps the
concurrency directory. No test is excluded, skipped or weakened; the
concurrency lane stays env-gated like the whole suite (never SQLite
evidence).

## 5. Boundaries

- **Zero migration/schema change** — the PK/FK property audit is
  recorded in §1; no `*/Database/Migrations/**` path is touched; the
  `migrations:gate` manifest is unchanged.
- No change to email copy, token TTL (24h), routes, CSRF protection,
  the GET read-only posture, the POST-only consumption or the
  buyer-safe response contract (T04/T05 lock them).
- HARN-01..08 are untouched (frozen — the separate work-order half
  governs HARN-09 alone); this batch's diff contains no
  `docs/audit/HARNESS/**` or harness workflow/script path.
- No production credentials, no production actions; the MySQL lane uses
  the CI service's test-only credentials via the env gate.
- The storefront checkpoint REMAINS HOLD after Batch F (owner-side
  gates unchanged: FM-ST-12 deliverability, FM-ST-05/06/08 decisions,
  FM-ST-14 staging, the browser/VLM pass).

## 6. Risks

- **CI4 strict-mode transaction poison** — the throwing-decorator lane
  rides `Tests\Support\TestCase`'s per-test `resetTransStatus()` +
  `transException(true)` harness (the 2026-12-19 lesson).
- **Connection-instance discipline on SQLite** — the DB-level rollback
  proof precedent (`InitiatePaymentAtomicityTest`, green in every CI
  run) establishes that model writes join the shared-connection
  transaction boundary; the MySQL concurrency lane is the authoritative
  race evidence (all connections on the repointed `default` group).
- **Anonymous-class decorator** — zero new support files; the decorator
  delegates the read/append path and throws only from `update()`, so
  the lane exercises exactly the persistence seam the invariant
  guards.
- **Red-run noise** — the red CI run fails the `Tests` step by design
  (2 expected lane failures); the failure lines are captured verbatim
  as the red evidence in the closure record, and the green run follows
  within the same session.
- **CI-feedback risk** — any lane bug surfaces as a red lane with a
  readable message and rides the house feedback loop (fix commit, run
  URL recorded).
