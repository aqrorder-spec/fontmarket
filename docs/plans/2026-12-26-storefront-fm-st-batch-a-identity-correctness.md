# STOREFRONT Batch A Remediation Plan — Identity Correctness: Serialized Password Reset + Side-Effect-Free Verification GET (+ email-transport observability)

- **Date:** 2026-12-26 (Asia/Jakarta)
- **Source findings:** `FONTMARKET-STOREFRONT-REAUDIT-2026-12-26-v1.md` (FM-ST-03 P1, FM-ST-04 P1, FM-ST-10 P2, FM-ST-11 P2) — the storefront re-audit HOLD decision; imported verbatim into `docs/audit/STOREFRONT/` at this batch.
- **Baseline:** re-audit audited HEAD `39577c5` (CI [51837388804](https://github.com/aqrorder-spec/fontmarket/actions/runs/51837388804) IN_PROGRESS at audit time → later completed SUCCESS); this batch's working baseline is `b568673` / CI [51899231452](https://github.com/aqrorder-spec/fontmarket/actions/runs/51899231452) SUCCESS. `git diff --stat 39577c5..b568673 -- modules/Identity modules/Notification app/Views/auth app/Config tests/feature/Modules/Identity tests/integration/Modules/Identity tests/_support/Notification` is EMPTY — every audited identity/email surface is identical at both baselines, so all four claims were re-verified first-hand at HEAD.
- **Pipeline:** superpowers (spec → plan → TDD red/green via CI → closure ledger); audit-first, no source changes outside this batch.

## 1. Spec (the safety invariants)

**INV FM-ST-03-RESET-SERIALIZED:** token claim, password persistence, and the pending-token sweep for `ResetPassword::handle()` are ONE serialized database transaction on the default connection. The ATOMIC conditional consumption (`WHERE consumed_at IS NULL`) is the FIRST write — the row-lock claim. For two parallel requests carrying the same valid token, driven as two independent processes over the real MySQL 8.4 schema: **exactly one** `handle()` returns true; the persisted password (Shield `auth_identities.secret2`, type `email_password`) is ALWAYS the successful request's password; the failed request's password is NEVER persisted; the token row is consumed exactly once; exactly one `identity.password_reset_completed` audit row lands. A password-persistence failure rolls the WHOLE transaction back — the claim is undone and the same link stays retryable.

**INV FM-ST-04-VERIFY-GET-SIDE-EFFECT-FREE:** `GET /auth/verify` performs ZERO state mutation — no token consumption, no `user_profiles.email_verified_at` stamp, no audit write — no matter how many times the link is fetched (email scanners/prefetchers cannot consume a one-time token). Only the deliberate, CSRF-protected `POST /auth/verify` (rate-limited like the other auth POST surfaces) consumes the token. Single-use, expiry, garbage, superseded-token, and generic-rejection (AUTH-001 no-enumeration) semantics are unchanged.

**INV FM-ST-10-RESET-DELIVERY-OBSERVABLE:** the transport accept/reject outcome of the reset email — the boolean `send()` return as well as a thrown failure — is recorded in the `identity.password_reset_requested` audit context (`delivered` true/false), mirroring the existing `RequestEmailVerification` convention. The client-facing response stays generic either way (AUTH-001: no account enumeration).

**INV FM-ST-11-EMAIL-NO-CROSS-TALK:** the shared CI4 email service (`service('email')`) is cleared — recipients, CC, BCC, reply-to, custom headers, AND attachments — before each message is configured, so no state crosses messages even when a prior send FAILED (CI4's `send()` auto-clear only runs on success; `setTo` replaces but CC/BCC/attachments/reply-to accumulate). The transport's accept/reject boolean passes through unchanged.

## 2. REA (verified at `b568673` — the four re-audit source claims, first-hand)

1. **FM-ST-03 (P1) confirmed.** `modules/Identity/Application/Commands/ResetPassword.php:63-79` — `ShieldUserRepository::changePassword()` persists the new password BEFORE `IdentityTokenRepositoryInterface::markConsumed()`; the two writes are NOT in a transaction, so two concurrent requests can both persist (different) passwords and the loser of the atomic consumption can report failure with its password already stored. `tests/integration/Modules/Identity/IdentityTokenAtomicConsumptionTest.php` proves the repository-level conditional update only — it never executes two concurrent `ResetPassword::handle()` operations (the exact gap this batch closes with the MySQL-concurrency lane).
2. **FM-ST-04 (P1) confirmed.** `modules/Identity/Config/Routes.php:44` maps `GET auth/verify` to `VerifyEmailController::verify()`; the controller (`Presentation/Auth/VerifyEmailController.php:28-44`) reads the token from the query string and immediately consumes it through `VerifyEmail::handle()` — a GET changes account state; a link prefetcher burns the one-time token.
3. **FM-ST-10 (P2) confirmed.** `modules/Identity/Application/Commands/RequestPasswordReset.php:67-78` calls `send()` inside a try/catch but never inspects the returned boolean; a `false` rejection is neither logged nor audited (contrast `RequestEmailVerification.php:86-100`, which audits `'delivered' => $sent`).
4. **FM-ST-11 (P2) confirmed.** `modules/Notification/Infrastructure/CiEmailSender.php:22-33` reuses the shared `service('email')` without `clear()`. Vendor source (CI 4.7.7 `system/Email/Email.php`): `clear($clearAttachments = false)` resets recipients/CC/BCC/headers/subject/body (attachments only when `$clearAttachments`); `setTo()` replaces `$recipients`, but CC/BCC/reply-to/attachments accumulate and `send($autoClear = true)` only clears on success — a rejected/failed send leaves full message state on the shared service.

Construction/impact sites (all verified in-source): Shield 1.5 `UserModel::save()` opens no transaction of its own (`parent::save` → model insert/update on the shared default connection) — the command-level transaction wraps it; `findByCredentials(['email'=>…])` joins `auth_identities` (`type = 'email_password'`, `secret` = email, `secret2` = password hash) — the concurrency lane's final-password check reads that exact row; `RegisterUser` + `DatabaseProvider::transact()` (rollback-and-rethrow on the default connection) are the established house transaction pattern this batch reuses.

## 3. Design

1. **`ResetPassword::handle()`** gains `DatabaseProvider` (the Identity module's established transaction seam) and serializes the mutation phase:
   pre-checks unchanged (email→user, hash→row, purpose/single-use/expiry) → `transact()`: **(a)** `markConsumed()` = the atomic claim (false ⇒ a parallel request won — NO password write of any kind); **(b)** `changePassword()` (false ⇒ `RuntimeException` ⇒ rollback — the claim is undone, the link stays retryable); **(c)** `deletePending()` sweep; commit. Audit `identity.password_reset_completed` moves to AFTER commit, success-only (the `RegisterUser` precedent). Constructor wiring: `Identity\Config\Services::resetPassword()` adds `databaseProvider()`.
2. **Verification surface:** `GET auth/verify` renders the new `app/Views/auth/verify.php` confirmation page (hidden token field, CSRF-protected form) with NO state change; `POST auth/verify` consumes through the unchanged `VerifyEmail` command and carries `ratelimit:10,60` like every other auth POST; both stay OUTSIDE the `noauth` group (the token is the credential, any session state). The emailed link URL is unchanged — it now lands on the confirmation page. Controller docblocks/view follow the `reset.php` conventions (`esc()` everywhere, generic AUTH-001 wording, no validity leak on GET).
3. **`RequestPasswordReset::handle()`** records `$sent = send(...)` (bool + Throwable both) and audits `'delivered' => $sent` — mirroring `RequestEmailVerification` line-for-line; the client flash stays generic.
4. **`CiEmailSender::send()`** calls `$email->clear(true)` (recipients/CC/BCC/headers AND attachments) before configuring each message.
5. **MySQL-concurrency evidence:** a new `reset` mode in `tests/mysql-concurrency/support/settle_child.php` boots the same CI4 console stack and drives the REAL `Identity\Config\Services::resetPassword()` command; the parent stages the user through the REAL Shield seam (`ShieldUserRepository::createUser`) and the token row directly, spawns TWO children back-to-back, and asserts the invariants. `MysqlConcurrencyTestCase::cleanConcurrencyTables()` gains `identity_tokens` + `auth_identities` (child-first, before `users` — the F-06 lesson).
6. **No migration or schema path is touched** (PK/FK audit N/A — verified below in §6).

## 4. TDD plan (red → green, executed by CI — PHP unavailable in the sandbox)

**Rewritten `tests/feature/Modules/Identity/EmailVerificationFlowTest.php`:**
- GET-with-valid-token lane: `assertOK()` + the confirmation copy renders; `identity_tokens.consumed_at` stays NULL; `email_verified_at` stays NULL (side-effect-free).
- NEW prefetch lane: TWO GETs with the same token (the scanner/prefetcher pattern) consume nothing; the deliberate POST afterwards still verifies.
- POST consumption lane: CSRF-header POST with the hidden-field token → redirect to login, profile stamped, audit row, token consumed.
- Single-use lane: second POST → same generic rejection, state untouched.
- Garbage + expired (staged row) tokens: POST rejected generically, no state change.
- Resend-supersede lane: stale-token POST rejected, fresh-token POST verifies; already-verified resend is an informational no-op (unchanged behavior, now expressed through POST).
- Guest resend gate lane: unchanged.

**Extended `tests/feature/Modules/Identity/ResetPasswordFlowTest.php`:**
- happy-path lane additionally asserts the audit context `{"delivered":true}`.
- NEW transport-rejection lane: `SpyEmail(accepts: false)` on the kernel seam → `auth/forgot` still answers the IDENTICAL generic redirect; the `identity.password_reset_requested` audit row carries `{"delivered":false}` (the FM-ST-10 invariant — observable rejection without enumeration).

**New `tests/unit/Modules/Notification/CiEmailSenderTest.php`:**
- `RecordingEmail extends CodeIgniter\Email\Email` — the REAL framework class, only `send()` intercepted to capture the full message state (recipients/CC/BCC/subject/body/headers/attachments) and return a scripted result; injected via `Config\Services::injectMock('email', …)` (BaseService mock precedence verified).
- consecutive-send lane: send A then send B → B's captured state contains ONLY B's recipient/subject/body.
- leftover lane: between sends, stage CC + BCC + reply-to + a custom header + an attachment on the shared service (a prior failed message's leftovers) → B's captured state contains NONE of them (cleared by `clear(true)`); pre-fix this lane fails (red).
- boolean passthrough lane: scripted `send()` result false → `CiEmailSender::send()` returns false; true → true.

**New `tests/mysql-concurrency/ResetPasswordConcurrencyTest.php`** (the FM-ST-03 acceptance, E2-style simultaneous race):
- R1: stage user (real Shield seam) + one valid token row; spawn child A (`reset`, password-1) and child B (`reset`, password-2) back-to-back; both children `ok`; EXACTLY ONE `changed`; token row `consumed_at` NOT NULL; `password_verify(winner, secret2)` true AND `password_verify(loser, secret2)` false (the final password is the WINNER's — the invariant the old ordering violated); exactly one `identity.password_reset_completed` audit row.

**Frozen:** `IdentityTokenAtomicConsumptionTest` (repository-level atomicity unchanged), `RegisterLoginFlowTest`, `OutboxProcessorTest`, `TemplateAdminAccessTest`, all non-Identity/non-Notification lanes. MysqlConcurrency assertion-count variance across runs is the recorded HARN-08 observation — not a regression signal.

## 5. Gates

- CI on the batch commit: Tests / Security suites, MysqlConcurrency (env-gated, ZERO skips), migration-gate chain (inventory/pre/migrate --all/post/migrate:status), composer audit (RECORD-ONLY), frontend build — all green.
- Acceptance (re-audit §3 FM-ST-03/04/10/11): serialized end-to-end reset with REAL concurrent database operations; GET side-effect-free + deliberate POST; delivery-rejection observable without enumeration; no email-service state crosses messages.
- The new lanes are source-level + real-MySQL-schema evidence. NOT claimed: real SMTP delivery, browser/VLM UX proof, load runs — owner-side gates unchanged (FM-ST-12 etc.).

## 6. Boundaries (explicitly out of this batch)

- Batch B (FM-ST-01 root storefront + FM-ST-02 add-to-cart CTA), Batch C (FM-ST-07 wishlist UX + FM-ST-09 specimen attribute), Batch D remainder (FM-ST-12 production sender/SMTP + boot guard), Batch E (FM-ST-08 newsletter scope, FM-ST-13 matrix reconciliation, FM-ST-14 k6 staging) — separate remediation batches in the re-audit's recommended order.
- FM-ST-05 (MFA enforcement) and FM-ST-06 (reset session revocation) are OWNER DECISIONS — no mechanism invented here.
- No migration/schema change (this batch touches no `*/Database/Migrations/**`) — migration PK/FK property audit N/A; `migrations:gate` chain must stay PASSED with an unchanged manifest.
- frontend-design/VLM/reference-image comparison: N/A — backend/view-seam batch without a browser capture path in this sandbox (the re-audit's own §7 limitation stands). Scale/measurement: N/A — no performance-path change.
