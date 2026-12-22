# Session-16 Audit Reconciliation & Evidence Consistency (2026-12-22)

> Owner order: "Fontmarket — Session 16 Audit Reconciliation & Evidence
> Consistency". Role: Senior Software Architect / QA Auditor / Security
> Auditor / Documentation Engineer. This is a CORRECTIVE audit after
> session 15: every document below is reconciled against the actual
> source code and the latest GitHub Actions results. **No application
> code was changed by this session** — every change is documentation
> (the one behavioral finding found is recorded as a finding, not
> unilaterally changed; see §5 and the final-status policy).
>
> Companion deliverables updated by this session:
> `MODULE-COMPLETION-MATRIX.md` · `MODULE-FLOW-ACCEPTANCE.csv` ·
> `MODULE-CREDENTIAL-REGISTER.md` · `MODULE-RELEASE-GATES.md` ·
> `SERVER-SIDE-VALIDATION-MATRIX.md` · `EXTERNAL-INTEGRATION-PLAN.md` ·
> `OWNER-VERIFICATION-CHECKLIST.md` · `SDD_LEDGER.md` · `PROGRESS.md` ·
> `ROADMAP.md` · `README.md` · `MEMORY.md` · audit `README.md`.

## 1. Actual baseline (fetched fresh this session — not assumed)

- **Repository main HEAD**: `236b1b9` (docs(readme) latest-run refresh —
  README-only; remote main == local tracked tree, clean).
- **Latest code-carrying commits**: `1173b12` (session-15 integration
  batch: PayPal / S3 SigV4 / clamd / IDR-USD) and `359fc72` (session-15
  CI fix: clamd test server spawn + ADR-0021..0024 + the three new audit
  deliverables — changes executed code in the TEST tree, so it is the
  last commit whose run executed NEW test code).
- **Documentation-only commits after the code batch**: `f4bb30f`
  (session-15 audit pack), `d9ca847` (SDD_LEDGER risk-register row fix),
  `236b1b9` (README latest-run line).
- **Actions board state (full paginated re-audit, len==total_count
  asserted — session-11 lesson)**: 44 runs total, **43 success / 1
  failure**; the single failure is run `50945591405` on `1173b12`
  (6 `ClamdAssetScannerTest` lanes — root-caused and fixed in
  `359fc72`, kept as the honest record).
- **Full workflow job/step results verified this session** (single job
  "PHP 8.4 / CI4 4.7", all 19+ post steps): for the code-carrying run
  `50946738866` @ `359fc72` — **every step `completed/success`**:
  install-gate (ADR-0014), migration gate chain (inventory
  **31 files / 18 namespaces**; clean-DB pre; migrate --all on MySQL
  8.4; post gate **64 tables / 81 FK / 109 unique / history==inventory
  (31 rows vs 31 files)**; migrate:status no-pending), main suite
  **`OK (1165 tests, 4837 assertions)`**, named Security suite
  **`OK (212 tests, 634 assertions)`**, composer audit exit 0
  (record-only), vite build green. Same step set green at the tip run
  `50948915449` @ `236b1b9` (doc-only commit — the workflow re-executes
  the identical suite; it is NOT counted as evidence for NEW application
  tests, which is why the code-carrying run is cited as the application
  evidence everywhere below).
- Doc-commit runs re-verified green: `50947812511` (f4bb30f),
  `50948133492` (d9ca847), `50948915449` (236b1b9).
- Migration counts RECALCULATED independently (not copied): module
  migration files on disk = 24 + Shield 1 + Settings 3 + Queue 3 =
  **31**; namespaces = 15 module + 3 vendor = **18**; the 64/81/109
  manifest and history==inventory verified from BOTH current runs' gate
  logs. No pending migrations (post-gate asserts it).

## 2. Discrepancy report — every correction made

The audit's standing rule: historical session records stay intact —
wrong figures inside them are superseded by THIS file and corrected in
the CURRENT-STATE lines (banner / gate tables / progress row) with an
explicit correction marker, never silently rewritten.

| # | Location | Stale/wrong statement | Correction (evidence) |
|---|---|---|---|
| C-1 | `README.md` banner | "Latest GitHub Actions run `50948133492` (main @ `d9ca847`)" | Stale by one commit — the `236b1b9` banner refresh was pushed before its OWN run completed; the actual latest run at audit time is `50948915449` @ `236b1b9` (success, 2026-12-22T01:54Z). Corrected; after this session's push the banner points at the session-16 run. |
| C-2 | `README.md` banner + session-15 entry | main-suite count "1165 tests / **4824** assertions" | Wrong: **4824 is the assertion count of the FAILED run 50945591405 on 1173b12** ("Tests: 1165, Assertions: 4824, Failures: 6"). Every GREEN run of the fixed tree (`50946738866`, `50948133492`, `50948915449`) reports **4837 assertions** (the `359fc72` fix added assertions). Corrected to 4837 with the failed-run provenance noted. Local-suite figures (4830) are a different lane (SQLite) and stay as recorded. |
| C-3 | `docs/PROGRESS.md` session-15 row | "run 50946738866 (359fc72) `success`: 1165 tests / 4824 assertions" and "CI 1165/4824→green" | Same root cause as C-2. Corrected in place to 4837 with an explicit `[corrected session 16]` marker; the session-16 row records the correction. The row is otherwise preserved verbatim (historical record intact). |
| C-4 | `docs/audit/MODULE-COMPLETION-MATRIX.md` header | "Audit baseline: repository main @ `497e2ec` … code-carrying run `50930673550` (1093 tests / 4637 assertions), Security 209/625" presented as THE baseline | Session-14 historical runs kept but explicitly re-labeled historical; the CURRENT baseline (tip `236b1b9`, code-carrying `50946738866` @ `359fc72`, 1165/4837 + Security 212/634) now heads the document. |
| C-5 | `MODULE-COMPLETION-MATRIX.md` §2.5 Asset D | "`LocalFilesystemAdapter` (local/dev), `S3SigV4UnavailableAdapter` (fail-closed stand-in — no real S3 calls, no env keys), `NoopAssetScanner` (dev). Production boot is fail-closed behind `FONTMARKET_ACK_UNSAFE_POSTURE`" — presenting local/noop as the ONLY adapters | Replaced with the current truth: the real `S3SigV4Adapter` (ADR-0022) and real `ClamdAssetScanner` (ADR-0023) are env-selected via `asset.storageAdapter=s3` / `asset.scanner=clamd` (`AdapterSelection`, raw-env, boot-order-safe; `Services::register` binds the selected classes); local/noop remain the DEV defaults; `S3SigV4UnavailableAdapter` is retained ONLY as the fail-closed presign stand-in while storage stays local; with s3+clamd selected the production posture is SAFE without the flag (guard lane proves). |
| C-6 | `MODULE-COMPLETION-MATRIX.md` §2.5 Asset E | "**BLOCKED** — real S3 credential set + AV service credentials are part of W3 owner work; **names to be defined at real-adapter implementation (never invented here)**" | Replaced: names are DEFINED by the landed adapters — `asset.s3.bucket/region/accessKeyId/secretAccessKey` (+ optional endpoint/pathStyle/useHttp) and `asset.clamd.host/port/socket/timeoutSeconds` (non-secret) — VALUES remain owner-set (credential register). |
| C-7 | `MODULE-COMPLETION-MATRIX.md` §2.10 Payment D | "`DatabaseProvider::paymentGateway()` registers ONLY `FakePaymentGateway` … **NO real provider adapter exists in the tree**" | Replaced: the registry match registers `fake` AND `paypal` — `PayPalPaymentGateway::fromEnvironment()` (ADR-0021; real Orders-v2 CAPTURE / statusFor / captures refund / official webhook verification / OAuth2 client-credentials token cache / sandbox-default base URL / unconfigured fail-closed); any other provider id still throws `GatewayUnavailable` (fail-closed). Tests stay MOCK-labeled; sandbox/live evidence owner-gated. |
| C-8 | `MODULE-COMPLETION-MATRIX.md` §2.10 Payment E | "**BLOCKED** — real gateway merchant keys TBD with DEC-006" | Replaced: DEC-006 is CLOSED — `payment.paypal.clientId/clientSecret/webhookId/apiBaseUrl` are DEFINED names, values owner-set (sandbox first); `payment.fakeWebhookSecret` stays dev/test-only. |
| C-9 | `MODULE-COMPLETION-MATRIX.md` §2.11 Delivery D/E | "streaming/signed URLs over real private S3 need staging; current streaming rides the same storage adapter seam (local adapter in dev/test)" / "rides the W3 S3 credential set" | Refreshed: the same seam now resolves to the REAL `S3SigV4Adapter` when `asset.storageAdapter=s3` — presigned GET (TTL-bound) and payload-signed operations proven by MOCK lanes; live private-bucket evidence owner-gated (W3 drill 5). Credentials: rides the named `asset.s3.*` set, values owner-set. |
| C-10 | `MODULE-COMPLETION-MATRIX.md` §3 item 5 | historical "registers ONLY the fake gateway … NO real adapter is shipped" without a supersession marker | Historical register kept; annotated as SUPERSEDED by session-15 (PayPalPaymentGateway now registered behind the seam — §2.10/§5). |
| C-11 | `docs/audit/MODULE-FLOW-ACCEPTANCE.csv` | 66 session-14 rows cited run `50930673550` as their CI evidence | Every one of those test paths is a member of the main `Tests` testsuite which executes in EVERY push run; the 66 `ci_run` cells now cite the CURRENT code-carrying green run `50946738866` (@`359fc72`; re-verified again at the tip runs `50948133492`/`50948915449`). Session-14's original run citation remains recorded HERE and in the audit README (history intact, current evidence current). All 81 cited test paths re-verified to exist on disk this session. |
| C-12 | `docs/audit/SERVER-SIDE-VALIDATION-MATRIX.md` header | "CI evidence for this baseline: run `50945591405`" — citing the FAILED run as the baseline evidence | Replaced with the green run `50946738866` @ `359fc72` (where V-1..V-4 + the clamd fix are all live); the failed run is kept as the recorded failure history. |
| C-13 | `docs/audit/SERVER-SIDE-VALIDATION-MATRIX.md` §4 | "The **3** defects this audit found and fixed (V-1..V-4)" | Counting error — the fix list has FOUR defects (V-1 header passthrough, V-2 Money precision, V-3 currency allowlist, V-4 settings-catalog EUR). Corrected to "four". |
| C-14 | `docs/audit/MODULE-RELEASE-GATES.md` G1 | "(current: `50930673550` @ `6b4d3e8`; tip `50932609291` @ `497e2ec`)" | Updated to the current baseline: code-carrying `50946738866` @ `359fc72`; tip runs green through the session-16 push. §3 item 6's Security-suite citation likewise updated to `50946738866` (212/634). Gate manifest numbers re-verified (§1 above) — not copied. |
| C-15 | `docs/audit/OWNER-VERIFICATION-CHECKLIST.md` header | "closed with recorded CI evidence at main `1173b12` (run recorded in docs/PROGRESS.md session 15)" | `1173b12`'s recorded run is the FAILURE; the green run is at `359fc72`. Corrected: evidence at `359fc72` (run `50946738866`). |
| C-16 | `docs/audit/EXTERNAL-INTEGRATION-PLAN.md` header | "Code baseline: main @ `1173b12`" | Refreshed to `359fc72` (the CI-fix tip of the session-15 batch; green run `50946738866`), with the IDR buyer-visible behavior note added to the currency section (see §5 below). |
| C-17 | `docs/audit/MODULE-CREDENTIAL-REGISTER.md` header | baseline note ended at session-15 commits | Session-16 re-verification line added (tip `236b1b9`, runs above); zero secret values in tree RE-VERIFIED this session (no `.env` committed; CI writes a throwaway). Content rows were already session-15-accurate. |
| C-18 | `docs/audit/README.md` | session-15 index block only | Session-16 index row added (this file + the reconciled citations). |

## 3. Actual implementation verification (traced config → request flow, not class existence)

**PayPal (ADR-0021)** — `modules/Payment/Infrastructure/Adapters/PayPal/`:
- Adapter: `PayPalPaymentGateway` over the frozen
  `PaymentGatewayInterface`; registry selection in
  `DatabaseProvider::paymentGateway()` matches `fake` \| `paypal`;
  `PaymentRules::provider()` reads `payment.provider`.
- OAuth2: `PayPalOAuthToken` — `grant_type=client_credentials`,
  per-instance cache with 60s early-expiry margin.
- Orders API: `createPayment` → POST `/v2/checkout/orders`
  (intent CAPTURE; amounts from the server-verified order snapshot;
  `custom_id` = order number anchor; `PayPal-Request-Id` idempotency);
  `statusFor` → GET `/v2/checkout/orders/{id}` (reconciliation mapping
  COMPLETED→succeeded with capture id + amount); `refund` → POST
  `/v2/payments/captures/{captureId}/refund`.
- Webhook verification: `verifyWebhook` → PayPal's OFFICIAL
  `/v1/notifications/verify-webhook-signature` with the five
  transmission headers + `webhook_id` + exact event; anything but
  SUCCESS throws `WebhookSignatureInvalid`; verified payload is
  whitelist-REDACTED before dispatch.
- Header forwarding: `WebhookController` forwards the FULL inbound
  header map (V-1 fix), case-insensitive lookup at the adapter.
- Currency capability: `assertProviderCurrency` checks
  `REST_CURRENCIES` (official list checked 2026-12-22) BEFORE any
  provider I/O — IDR not on the list → `UnsupportedCurrency::forProvider`
  (fail-closed; the IDR route is DEC-IDR-PAYMENT-ROUTE, owner TBD).
- Failure/timeout: `CurlPayPalHttpTransport` — TLS peer+hostname
  verification ON, connect+read timeouts, HTTPS-only protocol mask, no
  redirects; unconfigured credentials fail closed at first use;
  sandbox base URL is the explicit safe default (live is an owner
  change).
- Evidence tier: 23 lanes in `PayPalGatewayTest` — all explicitly
  MOCK-labeled (scripted transport) = CONTRACT tests, NOT provider
  integration. Sandbox/live = owner drills (checklist §B1/§B2).

**AWS S3 (ADR-0022)** — `modules/Asset/Infrastructure/Adapters/Storage/`:
- `S3SigV4Adapter` implements the frozen `S3PresignedAdapterInterface`;
  `AdapterSelection::storageAdapterClass()` (raw env, boot-order-safe)
  binds `s3` → adapter via `Services::register()`; env names
  `asset.s3.bucket/region/accessKeyId/secretAccessKey` (+ optional
  endpoint/pathStyle/useHttp) — missing mandatory values throw
  `StorageAdapterException::configurationMissing` at construction.
- SigV4: pure-PHP `S3SigV4Signer` (canonical request + string-to-sign
  + derived key); header auth AND query-string presigns;
  `presignUpload` binds key+method+**content-type**+TTL (STR-003) and
  returns the required-header contract; presign supports GET/PUT only.
- Operations put/get/exists/delete/copy carry payload-SHA256 signing
  (`x-amz-copy-source` on copy; `localReadablePath` materializes temp
  files); non-2xx → fail-closed exceptions.
- Signer correctness: cross-implementation vectors from the independent
  Python generator (`scripts/gen_sigv4_vectors.py`) — the vector check
  caught the real double-newline canonical-request defect at first run.
- Evidence tier: `S3SigV4AdapterTest` (18 lanes, mock transport) +
  `S3SigV4SignerVectorTest` — MOCK-labeled; live bucket = owner drill
  (checklist §B3).

**ClamAV clamd (ADR-0023)** — `ClamdAssetScanner`:
- INSTREAM protocol: `zINSTREAM\0` + length-prefixed chunks + zero
  terminator over TCP (`asset.clamd.host/port`, default port 3310) or
  unix socket (`asset.clamd.socket`, default
  `/var/run/clamav/clamd.ctl`); timeout `asset.clamd.timeoutSeconds`
  (default 30). Env-selected via `asset.scanner=clamd`.
- Verdicts: exact `stream: OK` is the ONLY clean verdict; `FOUND` →
  `ScanVerdict::REJECTED` with the signature; unreachable/timeout/
  garbage/dropped connections throw `ScannerUnavailable`.
- Quarantine: `ProcessUploadSession` leaves the upload quarantined in
  the `scanning` stage when the scan cannot complete — version never
  becomes ready, promotion impossible (pipeline lane proves);
  unscanned/infected files are never published or downloadable.
- Evidence tier: `ClamdAssetScannerTest` (8 lanes) drives the adapter
  against a protocol-level fake clamd server (ok/infected/garbage/
  drop/hang) — MOCK-labeled; real daemon = owner drill (checklist §B4).

All three selections are visible to `ProductionPostureGuard`
(`testProductionWithEnvSelectedRealAdaptersPasses`): s3+clamd = SAFE
posture, no `FONTMARKET_ACK_UNSAFE_POSTURE` flag needed.

## 4. Server-side validation audit (18 modules — re-verified this session)

Re-walked the enforcement points against code: required fields/types,
numeric precision (Money 0–2 fraction digits), the IDR/USD currency
allowlist at all five write gates (pricing write → checkout initiation
→ order placement → payment initiation → settings catalog), ownership/
IDOR scoping, vendor-customer boundaries, role/permission filters,
cross-module state transitions (TransitionGuard), file type/size/magic/
checksum validation, scan-state gating of readiness, payment
amount+currency integrity at initiation AND webhook settlement,
webhook signature verification before parsing, idempotency (checkout
key / order placement / payment attempt key / `UNIQUE(provider_event_id)`),
transaction+rollback wrapping, rate limiting, CSRF, XSS via view
escaping, SQLi via bindings, mass-assignment-free input shapes.
Every VERIFIED-CI row in `SERVER-SIDE-VALIDATION-MATRIX.md` names an
actual test path; every one of those paths is a member of the main
`Tests` testsuite executed in run `50946738866` (and every push run —
no lane is orphaned: `phpunit --testsuite Tests` runs the whole
`./tests` tree; phpunit.xml excludes only coverage SOURCE paths, not
tests). Corrections to that matrix this session: C-12 (wrong baseline
run citation) and C-13 ("3 defects" → four). No validation enforcement
claim was upgraded or downgraded — the enforcement code is unchanged
since `359fc72`, which is green.

## 5. IDR / USD — critical business flow (audited end-to-end)

Flow walked: Catalog pricing → Cart → Checkout → Order → Payment →
webhook settlement → Finance → License → Delivery.

| Question | Answer (code-traced, this session) |
|---|---|
| Which modules can process IDR? | Catalog pricing write, Cart, Checkout initiation, Order placement, Payment marketplace gate, Finance settlement/ledger (the marketplace set `SupportedCurrencies::ALL = ['IDR','USD']`); License issuance and Delivery grants are currency-agnostic downstream. |
| Which modules can process USD? | All of the above AND the PayPal route (USD is on PayPal's REST currency list). |
| Which payment routes support each currency? | `payment.provider=fake`: any currency of the marketplace set (dev/test harness — including IDR). `payment.provider=paypal`: **USD only** — IDR refused with `UnsupportedCurrency::forProvider` BEFORE any provider I/O (REST list checked 2026-12-22 against developer.paypal.com/api/codes/currency, page dated 2026-11-25). |
| Can IDR orders be created but not paid? | **Yes, with `payment.provider=paypal`:** `ConfirmCheckout` places the order FIRST (step 7/8, its own idempotent transaction), THEN initiates payment (step 9). For an IDR order the PayPal adapter fails closed, the checkout session stays in its pre-confirm status, NO payment attempt row is persisted (createPayment throws before persistence), the order stays `pending_payment`/unpaid, and expiry (`order:expire`) eventually reaps it if never payable. Safe, never half-settled. |
| Does checkout prevent an unsupported payment route BEFORE order creation? | **No** — the provider-capability gate fires at payment initiation (after the order is placed). The pre-order gates are the marketplace-currency allowlist (IDR/USD both pass) — no provider-capability pre-check exists in `InitiateCheckout`/`ConfirmCheckout` before placement. |
| Do the UI and server return an accurate explanation? | **Partially — documented finding (F-1):** the accurate reason ("Currency IDR is not supported by payment provider paypal … the owner must choose a payment route") is thrown by the adapter and preserved in the wrapped `GatewayUnavailable` message, but `InitiatePayment` wraps it in `GatewayUnavailable::forFailure` and `CheckoutController`'s generic `Throwable` arm shows the buyer only "Confirming your order failed. Please try again." (accurate reason → `writable/logs/` only). The fail-closed protection itself is intact and is NOT bypassed. Improving the buyer-facing accuracy is tied to DEC-IDR-PAYMENT-ROUTE (the right UX depends on the route the owner picks) — deliberately not unilaterally changed this session; recorded here + in the checklist §B5 expected observations. |
| Does order state remain safe after a failed payment attempt? | **Yes** — order placement is idempotent (replay returns the SAME order); a failed initiation persists no attempt/transaction; settlement happens ONLY on a signature-verified webhook whose amount+currency match the committed order snapshot (mismatch → recorded-only, no state change); `updateStatus()` is the ONLY post-insert mutation on orders. |
| Do the original order currency and amount remain immutable? | **Yes** — `DatabaseOrderRepository` documents and enforces: the only post-insert mutation is status (+ `paid_at`); currency/amount columns are never updated; webhook path re-reads the snapshot for verification. |

**DEC-IDR-PAYMENT-ROUTE stays OPEN** (owner decision; options in
ADR-0021 §3 / SDD_LEDGER TBD register): restrict PayPal to USD orders;
ratify a conversion/settlement posture with a real rate source (new
business decision, policy never invented); or add a second provider for
IDR. No second provider was invented; no conversion/settlement rules
were invented; nothing was closed on the owner's behalf.

## 6. Credential-free module audit (no external credentials required)

Modules with NO external credential in scope — re-verified flows,
validation, authorization, error handling, persistence, transaction
consistency, automated + regression coverage (lanes are members of the
CI main suite, run `50946738866`):

- **Creator** (7 lanes: authz/IDOR/transitions/payout-encryption/slug/
  migration/public-visibility) — remaining: KYC ratification (DEC-014)
  is policy, not code.
- **License** (8 lanes incl. issuance, receipt hash, transitions) —
  remaining: DEC-012/013 policy TBDs.
- **Catalog** (25 lanes incl. IDOR, moderation workflow, EXPLAIN) —
  remaining: staging pagination/cache check (owner W2).
- **Search** (8 lanes; REAL MySQL FULLTEXT adapter executes on the CI
  MySQL lane) — remaining: staging relevance review (owner W2).
- **Cart** (6 lanes) — remaining: production-MySQL repricing/
  concurrency verification (owner).
- **Order** (6 lanes incl. placement idempotence + supported-currency
  gate) — remaining: refund-policy subset (DEC-012).
- **Checkout** (8 lanes incl. confirm re-pricing, coupon, currency
  gate) — remaining: guest checkout (DEC-009) — authenticated-only is
  the enforced safe subset.
- **Analytics** (11 lanes incl. funnel, EXPLAIN, coverage gate) —
  remaining: retention/consent policy (owner).
- **Promotion** (coupon core lanes) — remaining: first live coupon
  rules (owner policy).
- **Admin** (7 lanes) — remaining: owner ops drill (W6).
- **Settings** (4 lanes incl. vendor-DB persistence) — remaining:
  production-MySQL verification (owner; phpunit lane is SQLite by
  design, MySQL rides the migration gate).

None of the eleven is blocked on PayPal/S3/ClamAV/SMTP/Finance
credentials — their flows are database-local and CI-verified on the
current code-carrying run. Engagement is N/A — POST-MVP (designed inert
placeholder; activation = new PO scope).

## 7. Release gate reconciliation

- All gate evidence updated to the code-carrying run `50946738866` @
  `359fc72` (C-14); tip-run lineage (doc-only commits) re-verified green
  but explicitly NOT used as proof of new application tests.
- Recalculated (not copied): migration inventory 31 files / 18
  namespaces (independent disk recount §1); schema manifest 64 tables /
  81 FK / 109 unique + history(31)==inventory(31) + no-pending — read
  from BOTH current runs' post-gate logs; CI step semantics verified
  (the gate steps fail the job on any manifest drift; the Security
  suite step fails the job on regression; composer audit is
  record-only by documented design).
- The numbers did not drift since session-15 — no new migration shipped
  in the doc-only commits (verified: f4bb30f/d9ca847/236b1b9 touched
  docs only).

## 8. Remaining owner decisions (nothing closed on the owner's behalf)

1. **DEC-IDR-PAYMENT-ROUTE** (open; session 15) — the IDR payment route
   (PayPal cannot process IDR per the official REST list).
2. **DEC-008** — default currency (the SUPPORTED set IDR/USD is decided;
   the DEFAULT is not).
3. **DEC-009** — guest checkout (authenticated-only is the enforced
   subset).
4. **DEC-010 / DEC-011 / DEC-012 / DEC-013 / DEC-014** — commission
   model / payout schedule+provider / refund+revocation / license
   taxonomy / KYC.
5. Owner gates **W1/W2/W3/W4/W6** and **WAV-01** — unchanged, no owner
   task marked complete; the §B–§D boxes in
   `OWNER-VERIFICATION-CHECKLIST.md` remain deliberately unchecked.

## 9. Tests missing or not executed by CI (the honest list)

1. **No feature-level lane drives `payment.provider=paypal` through the
   HTTP confirm flow** (all feature lanes run the fake gateway). The
   IDR+PayPal confirm outcome (order placed + stays unpaid + buyer
   generic flash + accurate log line) is therefore suite-unproven at the
   FEATURE tier; the adapter-level (`PayPalGatewayTest` IDR refusal),
   command-level (`InitiatePaymentTest` currency gate), and checkout
   currency-gate lanes ARE green. A feature lane was deliberately NOT
   added: the desired buyer-facing behavior depends on
   DEC-IDR-PAYMENT-ROUTE (see finding F-1) — adding it now would encode
   a UX the owner has not chosen.
2. **PayPal sandbox/live, S3 live-bucket, real clamd drills** — cannot
   run in CI (need owner credentials/infrastructure by design); they
   are the §B owner drills, not CI tests.
3. **Load-test driver + backup-restore rehearsal** — scripts committed
   (`scripts/load/k6_equivalent.py`, `seed_loadtest.py`), execution is
   owner/staging per WAV-01 (documented, unchanged).
4. **MySQL-only proof** for Settings persistence and Search FULLTEXT
   rides the migration gate / CI MySQL lane rather than dedicated
   phpunit MySQL lanes (documented design; phpunit lane is SQLite).
5. No other gap found: every test file under `./tests` is executed by
   the `Tests` testsuite in every push run (no phpunit exclusion of
   test files — verified; the Security suite is a curated SUBSET that
   additionally fails the job on regression).

## 10. Final status policy (re-affirmed)

Six dimensions stay independent; provider integration stays
PARTIAL-MOCK for Payment/Asset/Delivery (adapter code + labeled mock
tests — never counted as integration); no STAGING-VERIFIED /
OWNER-VERIFIED / COMPLETE anywhere (owner evidence does not exist yet);
W1/W2/W3/W4/W6 and WAV-01 untouched; DEC-IDR-PAYMENT-ROUTE open.
Ladder after this session: 17 in-MVP modules CI-VERIFIED, Engagement
N/A — POST-MVP, COMPLETE = 0 — unchanged from session 15, now with
every citation pointing at the SAME verified baseline.

## Session-17 postscript (2026-12-22) — finding F-1 remedied at the pre-order layer

This document is the SESSION-16 record and is preserved unchanged above
(reconcile-not-erase). Session 17 (ADR-0025) executed F-1's remedy
without closing the underlying owner decision:

- The refusal moved to a PRE-ORDER capability preflight: the NEW
  additive seam `ProviderCapabilityQueryInterface` (Payment module;
  frozen contracts untouched) is consulted between the money floor and
  `placeOrder`, so an unsupported provider x currency route (PayPal x
  IDR) no longer places the order first — no orphaned `pending_payment`
  row, no doomed provider call, checkout session stays `initiated`.
- The buyer-facing flash is now domain-specific and buyer-safe
  (`PaymentRouteRefused` — names the currency, states no order placed /
  nothing charged); provider ids + capability lists stay in the log
  lane. §B5 of the owner checklist records the new expected
  observables.
- **DEC-IDR-PAYMENT-ROUTE remains OPEN** — nothing about the route was
  decided; the fail-closed half simply moved earlier. The session-16
  F-1 text above is the historical record of the pre-session-17
  behavior.
- Session-17 evidence: code-carrying run `50965150340` @ `9d498ce`
  (1186/4933 + Security 228/701, gates unchanged 31/18/64/81/109,
  history==inventory); three intermediate failing runs
  (`50959887123`/`50962714457`/`50963448598`) kept as honest history —
  see PROGRESS session 17 for the root-cause register.
