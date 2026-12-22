# SESSION-18-DISCOVERY — Repository State & Code-Level Findings

> Owner order: "SESSION 18 — Codebase Refactoring, Architecture Compliance, Security
> Hardening & Release Verification". Discovery executed 2026-12-22 against the LIVE
> remote state (never assumed from prior session notes). Session-17's summary was
> stale in one respect and is corrected here: Session 17 WAS fully executed and
> pushed (preflight at `5aba5ca`, regression fixes `1cbbbdd`/`8960f7d`/`1cd7916`/
> `9d498ce`, docs `527c09d`/`0d5b25d`) — the repository is the source of truth.

## 1. Baseline (verified at session start)

| Item | Value |
|---|---|
| Remote/local main | `0d5b25d` (in sync, 0/0 ahead/behind) |
| Latest green run | `50967404676` @ `0d5b25d` (docs-only; run #88) |
| Latest code-carrying green run | `50965150340` @ `9d498ce` (main 1186/4933 + Security 228/701; gates 31/18/64/81/109) |
| Actions board | 53 runs, no failures (the 4 session-17 intermediate red runs `50959887123`/`50962714457`/`50963448598`/`50964329633` are honest history, all root-caused and fixed in-batch) |
| Working tree | clean (only pre-existing local artifacts: `package-lock.json`, `writable/*.sqlite` rehearsal files — not tracked, not committed) |
| Sandbox | PHP 8.4.28 re-provisioned from the cached Debian pool debs (sandbox recycled between sessions); MySQL NOT available locally → the MySQL 8.4 migration gate rides the real CI run (project convention; the SQLite disposable lane validates chain mechanics locally) |

## 2. Session-17 payment preflight — verified IN CODE (Phase 2 ground truth)

Traced the complete execution path `CheckoutController::confirm` →
`ConfirmCheckout::handle` step 7a → `ProviderCapabilityQueryInterface::assertRouteSupported`
→ `ProviderCapabilityQuery` (pure lookup over `DatabaseProvider::PROVIDER_CAPABILITY`)
→ refusal translated to buyer-safe `PaymentRouteRefused` / `PaymentHandoffFailed`
BEFORE `placeOrder`. All 13 required payment-safety test lanes from the Session-18
spec already exist (session-17):

1. PayPal USD (feature `CheckoutConfirmPaymentRouteTest` + unit `ProviderCapabilityQueryTest`),
2. PayPal IDR pre-order refusal, 3. fake dev/test, 4. unknown provider (unit + feature
+ the seam-resolution surface), 5. unsupported currency (marketplace floor + provider
set), 6. capability lookup without credentials (pure map — no adapter instantiation,
asserted by the registrar + construction lanes), 7./8. no order row / no payment-attempt
row after refusal (feature DB-state assertions), 9. repeated confirmation idempotency
(`testADoubleConfirmIsIdempotent` + `InitiatePaymentTest` replay lanes), 10. handoff
failure (`PaymentHandoffFailed` lane), 11. duplicate webhook
(`ProcessWebhookTest::testDuplicateWebhookProducesNoSecondBusinessEffect`), 12. invalid
signature (missing header + FAILURE verdict lanes), 13. amount/currency mismatch
(`InitiatePaymentTest` + `ProcessWebhookTest::testAmountMismatchLeavesAllStateUnchanged`).

Also re-verified with no defect found: `ProcessWebhook` idempotency anchors
(UNIQUE provider_event_id; verified-transaction guard; amount cross-check; redaction),
`InitiatePayment` amount/currency/order-status gates, `PlaceOrder` arithmetic
re-validation + idempotency, `WebhookController` full-header forwarding + reply
envelope, PayPal adapter family (OAuth token cache with expiry margin, TLS-verified
cURL transport, official webhook verification, whitelist redaction, sandbox-default
base URL), S3 SigV4 adapter (vector-proven signer, presign binding, 403 fail-closed),
ClamAV INSTREAM scanner (fail-closed posture), SMTP (see §3 — a suspected defect that
turned out to be correct).

## 3. Suspected defects DISMISSED after source-level verification (no change made)

Per the session rule — never "fix" a non-defect; these were investigated to root
cause and left unchanged, recorded so future sessions do not re-chase them:

- **`Config\Email` never calls `env()`** — suspected: SMTP credentials could not be
  injected. FALSE: CI4 `BaseConfig::__construct()` (verified in
  `vendor/.../Config/BaseConfig.php` `initEnvValue()`/`getEnvValue()`) automatically
  maps env keys `<shortclassname>.<property>` onto config properties — `email.SMTPHost`
  in `.env` populates `$SMTPHost` with zero code, which is exactly how the CI workflow's
  `database.default.*` keys reach `Config\Database`. The credential register's
  "(Config\Email properties, CI4 .env convention)" wording is ACCURATE.
- **`ClamdAssetScanner` never `fclose`s the clamd connection** — suspected socket/FD
  leak on the exception paths. FALSE as a runtime leak: the socket is a plain local
  resource with no other references; PHP's refcounting closes it deterministically at
  frame teardown (return or exception unwind). The `finally { fclose($handle); }` for
  the FILE handle is the same hygiene. No production impact; no change.
- **`AssetProcessQueueCommand` calls `db()->table(...)` in Presentation** — the only
  db access in any Presentation layer across 18 modules. DOCUMENTED convention
  exception (CLI projections own their read-only column/state lists — Search-module
  precedent in the class docblock); writes flow through the normal use case. Not a
  violation.

## 4. CONFIRMED defects (fixed this session; see the reconciliation + ledger)

| # | Severity | Layer | Finding | State |
|---|---|---|---|---|
| D-1 | HIGH (test infra) | CI4 View + test base | Shared-renderer data pollution: `Config\View::$saveData = true` + FeatureTestTrait never resets the renderer → a 404 lane's `notFound=true` branch flag survived into later renders of the same view in ONE phpunit process; plain `vendor/bin/phpunit` (both suites in one process) failed deterministically on `LibraryAccessTest::testBuyerSeesOwnLibraryRows`; CI masked it by running the suites as separate invocations (bootstrap deletes the shared SQLite between them). | FIXED + regression lane + VERIFIED (local 1421/5672 single-process green; CI 1192+229 green) |
| D-2 | HIGH (payment ops) | Payment/ReconcilePayments | Reconciliation could ONLY recover the statusFor key by parsing the fake adapter's `?ref=` redirect parameter — the REAL PayPal approve link carries `?token=`, so every PayPal attempt (DEC-006 landed) reconciled as `no-provider-reference` = the lost-webhook money-recovery sweep was dead code for the selected provider. The class docblock itself said the column was needed "once DEC-006 lands". | FIXED: provider_reference column (migration 2026-12-22-050000) persisted by InitiatePayment; reconcile reads the stored column (legacy `?ref=` parse demoted to fallback); 5 first-ever reconcile lanes + persistence assertion; VERIFIED (CI MySQL 8.4 green) |
| D-3 | MEDIUM (test infra) | ProviderCapabilityQueryTest | Registrar-wiring lane depended on `pre_system` having fired in an EARLIER unrelated test (module factories register at pre_system; only feature-lane requests fire it) — ad-hoc multi-file unit runs failed with "Service providerCapabilityQuery is not registered". Reproduced identical on pre-change code (stash check). | FIXED: setUp() calls `PaymentServices::register()` (idempotent); VERIFIED |

## 5. Architecture/quality sweeps (Phase 4) — no additional confirmed defects

- `declare(strict_types=1)`: 723/723 module PHP files.
- No `dd`/`var_dump`/`die` leftovers; no `eval`/`unserialize`/`system` sinks (only the
  two hardened `curl_exec` transports).
- Views: every dynamic echo routes through `esc()`/`money_fmt` (pattern-checked all
  view files).
- N+1 heuristics over all Application/Queries + repositories: the per-line reads in
  `ConfirmCheckout::revalidatedItems` are the documented CHK-002 live-revalidation
  design; all `foreach($where)` hits are query-builder loops; batch reads use
  `findMany`/identity maps.
- Migration inventory grows 31→32 files / module count 24→25 (D-2's additive column
  migration) — `MigrationInventoryTest` expectation updated accordingly; gate floors
  (tables/FK/unique) unaffected (additive nullable column, no index).

## 6. Phases not yet executed at discovery time

Phase 1 (doc reconciliation F-06/F-07/F-08 — session 17 closed them; session 18
re-verifies at the new baseline and refreshes evidence), Phase 5 (full local suite +
gates — executed in §4's verification), Phase 6 (evidence ledger + reconciliation —
this batch), Phase 7 (commit/push/CI — commits `4712c66` + `c1c2242`, CI run
`50977156856` @ `c1c2242` `success`).
