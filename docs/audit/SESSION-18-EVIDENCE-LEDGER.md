# SESSION-18-EVIDENCE-LEDGER — Executed Evidence Register

> Owner order: "SESSION 18 — Codebase Refactoring, Architecture Compliance, Security
> Hardening & Release Verification", 2026-12-22. States used: PASS / FAIL / NOT RUN /
> MOCK ONLY / MANUAL REQUIRED / BLOCKED / N/A POST-MVP; tiers: CI-GREEN /
> MOCK-CONTRACT / OWNER-SANDBOX / STAGING-VERIFIED / OWNER-PRODUCTION /
> OWNER-VERIFIED / COMPLETE.

## A. Repository & CI

| # | Check | Command / source | Environment | Result | State |
|---|---|---|---|---|---|
| A-1 | Branch/HEAD parity at start | `git fetch` + `rev-list --count` | local clone vs origin | main `0d5b25d`, 0/0 ahead/behind | PASS |
| A-2 | Latest runs audited | GitHub Actions API (runs list) | remote | latest green `50967404676` @ `0d5b25d` (docs-only); code-carrying `50965150340` @ `9d498ce`; the 4 session-17 intermediate red runs kept as honest history | PASS |
| A-3 | Code batch committed | `git commit` ×2 logical groups | local→origin | `4712c66` (fix-test), `c1c2242` (feat-payment) pushed to main | PASS |
| A-4 | Code-carrying CI green | run `50977156856` job `PHP 8.4 / CI4 4.7`, job-id 157376263242, logs fetched | GitHub MySQL 8.4 lane | `success`, every step green (details §B) | PASS — CI-GREEN |

## B. Gates & suites (CI run `50977156856` @ `c1c2242`, unless noted)

| # | Check | Actual output | State |
|---|---|---|---|
| B-1 | Migration gate — inventory | "Migration inventory: 32 file(s) across 18 namespace(s)." PASSED | PASS |
| B-2 | Migration gate — pre (clean DB) | PASSED — database is clean | PASS |
| B-3 | migrate --all | new migration 2026-12-22-050000 ran in chain (visible in local chain log; MySQL lane identical manifest) | PASS |
| B-4 | Migration gate — post | "Schema: 64 table(s), 81 foreign key(s), 109 unique index(es). History: 32 row(s) vs 32 inventory file(s)." PASSED | PASS |
| B-5 | migrate:status no-pending | no `---` cells (job continued; gate assertion enforced in ci.yml) | PASS |
| B-6 | Main testsuite | OK (1192 tests, 4967 assertions) | PASS |
| B-7 | Security testsuite | OK (229 tests, 706 assertions) | PASS |
| B-8 | composer audit --locked | exit status 0 (recorded; triage = owner decision) | PASS (record-only by policy) |
| B-9 | Frontend build | "✓ built in 113ms" | PASS |

## C. Local verification (sandbox, PHP 8.4.28, SQLite tests lane)

| # | Check | Actual | State |
|---|---|---|---|
| C-1 | Combined single-process full suite (`vendor/bin/phpunit` — BOTH suites, one process) | after D-1 fix: OK (1421 tests, 5672 assertions); before: FAILURES (1414/5631, 1 failure — the defect itself) | PASS (defect fixed; the invocation CI cannot see) |
| C-2 | `--testsuite Tests` | OK (1192 tests, 4966 assertions) — known −1 driver-dependent delta vs CI | PASS |
| C-3 | `--testsuite Security` | OK (229 tests, 706 assertions) | PASS |
| C-4 | Local migration gate chain (disposable SQLite lane, `scripts/local_gate_chain.sh`) | 32 files / 32 history==inventory, post PASSED (64/80/47 — SQLite FK counting differs from MySQL by documented nuance) | PASS (chain mechanics; MySQL verification = B-4 on CI) |
| C-5 | composer audit --locked | "No security vulnerability advisories found." exit 0 | PASS |
| C-6 | npm run build | built, 83 ms | PASS |
| C-7 | php -l on all 14 changed files | clean | PASS |
| C-8 | git diff --check / status hygiene | clean; no secrets, no generated files committed (local artifacts `package-lock.json` + `writable/*.sqlite` never tracked) | PASS |

## D. Defect register (the session's code work; see the reconciliation for narrative)

| # | Defect | Root cause | Fix commits | Regression coverage | State |
|---|---|---|---|---|---|
| D-1 | Shared-View renderer data pollution across simulated requests in one phpunit process (`saveData=true` + FeatureTestTrait resets request/filters/validation but NOT the renderer) → library listing 404 lanes' `notFound=true` flag leaked into later index renders; plain `vendor/bin/phpunit` failed deterministically; CI masked it (two separate invocations) | CI4 View::render persists data; view() merges fresh over SAVED data; absent keys retain stale values | `4712c66` — `Tests\Support\TestCase::setUp()` resets the shared renderer (`Services::resetSingle('renderer')`) | `LibraryAccessTest::testBuyerListingAfterEarlierNotFoundRendersTheRow` (declaration order after the 404 lanes so a class-only run reproduces the chain) — observed failing pre-fix, green post-fix | IMPLEMENTED + VERIFIED (C-1, B-6/B-7) |
| D-2 | Reconciliation (PAY-006) could never resolve REAL-provider attempts: the only inquiry-key recovery parsed the FAKE adapter's `?ref=` redirect param; PayPal approve links carry `?token=` → every PayPal attempt reconciled as `no-provider-reference` (money-recovery sweep dead for the selected provider; the class docblock itself said the column was needed once DEC-006 lands) | No provider_reference persisted on payment_attempts | `c1c2242` — migration `2026-12-22-050000` (nullable column, reversible); `PaymentAttempt.providerReference` through entity/model/repo projection; `InitiatePayment` persists `PaymentGatewayResult->reference`; `ReconcilePayments` uses the stored column (legacy `?ref=` parse demoted to documented fallback) | `ReconcilePaymentsTest` (5 lanes — PayPal-shaped stored-reference reconcile incl. the exact previously-dead scenario; legacy fallback; already-verified skip; amount-mismatch no-state-change; unknown/pending unresolved) + `InitiatePaymentTest` persistence assertions — previously the reconcile command had ZERO direct coverage | IMPLEMENTED + VERIFIED (B-1..B-7) |
| D-3 | `ProviderCapabilityQueryTest` registrar lane depended on `pre_system` having fired in an earlier UNRELATED test; ad-hoc multi-file unit runs failed "Service providerCapabilityQuery is not registered" (reproduced identical on pre-change code) | module factories register at pre_system (feature requests fire it; bare unit runs do not) | `4712c66` — setUp() calls `PaymentServices::register()` (idempotent) | the existing registrar lane itself, now order-independent (re-verified with the previously-failing two-file invocation) | IMPLEMENTED + VERIFIED |

## E. Phase 2 payment-safety verification (13 required lanes)

All 13 lanes exist and are green in run `50977156856`: PayPal USD (feature+unit) —
PASS; PayPal IDR pre-order refusal — PASS; fake provider dev/test — PASS; unknown
provider (unit + feature + seam-resolution surface) — PASS; unsupported currency —
PASS; capability lookup without credentials (pure map) — PASS; no order row after
refusal — PASS; no payment attempt after refusal — PASS; repeated confirmation
idempotency — PASS; handoff failure — PASS; duplicate webhook — PASS; invalid
webhook signature — PASS; amount/currency mismatch — PASS. Postfix-refusal paths
re-verified end-to-end after the D-2 changes (payment lanes re-run locally and on CI).

## F. Phase 3 external integrations — review-only dispositions (no code change; honest tiers)

| Integration | Review result | Tier | State |
|---|---|---|---|
| PayPal (OAuth2/Orders/Capture/refund/webhook-verify/redaction) | code-verified sound (token cache + margin, TLS-verified transport, official verification service, whitelist redaction, sandbox default); reconcile capability fixed by D-2 | MOCK-CONTRACT (adapters tested through scripted transports) | PASS (review) / OWNER-SANDBOX pending |
| AWS S3 (SigV4/presign/object-key/403 posture) | code-verified (cross-implementation vector proof; key shape gate; 403 fail-closed) | MOCK-CONTRACT | PASS (review) / OWNER-SANDBOX pending |
| ClamAV clamd (INSTREAM/verdicts/timeout/quarantine/fail-closed) | code-verified (exact-"stream: OK" only; FOUND → REJECTED; unavailable → ScannerUnavailable; suspected socket-leak investigated and dismissed — PHP refcount closes the resource) | MOCK-CONTRACT (protocol-level fake clamd) | PASS (review) / OWNER-SANDBOX pending |
| SMTP (config/null-sender/outbox/retry/recording) | code-verified (CI4 BaseConfig auto env injection confirmed in vendor source — the suspected "credentials can't be injected" defect was FALSE); DispatchEmailNotification records every attempt, never re-throws into the drain | config convention verified | PASS (review) / OWNER-SANDBOX pending |

## G. Remaining technical debt (RECOMMENDATION, not IMPLEMENTED)

- G-1: reconcile synthetic `recon-<reference>` provider_event_id markers are NOT
  unique-constrained; a second reconciliation of the same attempt is blocked only by
  the verified-transaction guard (sufficient today; a UNIQUE would harden).
- G-2: `payment_attempts.provider_reference` has no index — the column is a value
  passed to statusFor, not a query predicate; add an index only if a future
  provider-scoped admin lookup needs it.
- G-3: the migration-gate unique/fk floors on the SQLite lane (47/80) diverge from
  MySQL (109/81) by driver nuances — documented, floors are minimums, CI lane is
  authoritative.
- G-4: `MODULE-FLOW-ACCEPTANCE.csv` reconcile rows still cite the session-16 tier;
  a refresh to the session-18 run belongs to the next audit pack (not required for
  correctness; the lanes' evidence lives in the suites themselves).

## H. Owner actions (preserved, not executed by this session)

1. Owner sandbox verification of PayPal/S3/ClamAV/SMTP (OWNER-VERIFICATION-CHECKLIST
   §B–§D; W3/W4) — unchanged, now including the reconciliation sweep procedure
   (EXTERNAL-INTEGRATION-PLAN PayPal §, refreshed by R-1).
2. W6 staging + WAV-01 sign-off — unchanged.
3. DEC-IDR-PAYMENT-ROUTE — still OPEN; the D-2 change never touches currency
   routing (no conversion, no bypass).
4. Hourly `spark payment:reconcile` scheduling (owner wires `app/Config/Tasks.php`
   by documented design) — now actually capable of reconciling PayPal attempts.

## I. Release readiness decision

Code, tests, gates and CI are green at `c1c2242` (CI-GREEN tier). Ladder unchanged:
**17 in-MVP modules CI-VERIFIED; Engagement N/A — POST-MVP; COMPLETE = 0.** Release
readiness remains gated on owner-side verification (the §H items) — nothing in this
session claims or implies production readiness.
