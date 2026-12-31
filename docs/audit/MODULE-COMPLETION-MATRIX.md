# Module Completion Audit Matrix (session 14; sessions 15–18 updates)
> **WO Phase 7 evidence re-base (2026-12-31, WO §10.1 — history preserved):**
> the current code-carrying evidence for every gate reference below is CI run
> `52839620894` @ `da47b6e56d99…` (job `PHP 8.4 / CI4 4.7`: syntax gate,
> migration gate chain, Run tests, Security harness, MySQL 8.4 concurrency
> suite, **CommerceE2E suite**, composer audit record, frontend build — every
> step read step-by-step through the Actions jobs API this session) plus the
> Browser Agent Smoke run `52839621043` at the same SHA (check run
> `163570549239`: 64 passed / 0 failed / 8 known-fail / 2 workaround). The
> Phase 4–5 findings F-1..F-23 are carried by the master inventory §14–§15
> and the five §10.3 reports; the flow matrix now carries the full §10.1
> nineteen-column contract (114 rows) with the §10.2 validator
> (`scripts/docs-audit-sync/flow_matrix.py`) wired into Docs Audit Sync. The
> agent-side/owner-side distinction is unchanged: G1's chain stays agent CI
> evidence and §2's W1–W6 owner halves stay the owner's alone.


> **Wave A 28-module extension (2026-12-28, Audit Wave A):** this matrix
> remains the **18-root in-MVP completion matrix** (its module ladder: 18 roots
> — twelve CI-VERIFIED-class, six BLOCKED-class per the §2 rows and the
> counts line below, unchanged). The owner-supplied 28-module SSOT adds ten
> target domains with **no standalone module root** (`Content`, `Localization`,
> `Services Marketplace`, `Marketing`, `Tax / Compliance`, `Support / Dispute`,
> `Integration Hub`, `Developer / Public API`, `Automation`, `Operations`) plus
> the **marketplace operating-mode control plane** (MOM-00..MOM-08: NOT
> EVIDENCED in the tree — first-hand discovery grep returned zero
> `OperatingMode`/`CapabilityRegistry`/`MarketplaceConfiguration` paths). Those
> rows, the read-only discovery evidence, the owner decision register and the
> production-verification register (PV-01..PV-11) are tracked in the NEW
> authoritative inventory: **`docs/audit/MODULE-28-MASTER-INVENTORY.md`** (first
> -hand counts at HEAD `6b08565`; the read-only discovery proved the ten
> no-root claim; the MODULE-EVIDENCE.csv Engagement row was corrected in the
> same batch). Current code-carrying evidence: run `52283553054` @ `9a7f2b8`
> (Tests 2135/9707 + 37 skips; Security 260/834; MysqlConcurrency 37/2293;
> migrations:gate 3× PASSED; composer audit 0). The session blocks below stay
> byte-identical (append-only; the historical counts line is untouched).

> **ADR-0026 activation reconciliation (2026-12-26, STOREFRONT Batch E /
> FM-ST-13):** the summary-table Engagement row and the counts line below now
> match this document's own §2.18 (CI-VERIFIED per the 2026-12-23 owner scope
> activation; evidence run `51122232125` @ `c6959ad`). The earlier
> "N/A — POST-MVP" cells and the §3 discrepancy item 4 are superseded
> (history retained in place); the activation batch wrote no PROGRESS/MEMORY
> rows — retroactively recorded in PROGRESS with this batch. Zero app code,
> zero schema paths (PK/FK audit N/A; gate manifest unchanged).

> **Session-18 update** (2026-12-22, code batch `4712c66` + `c1c2242`):
> the Payment detail's reconciliation NEEDS_REVIEW ("reference recovered
> from the fake redirect_url 'ref' query parameter — documented,
> sandbox-only") is SUPERSEDED — `payment_attempts.provider_reference`
> (migration 2026-12-22-050000) now persists the gateway's own session
> reference at initiation and `payment:reconcile` inquires by the STORED
> column, so the lost-webhook recovery sweep is REAL-provider-capable
> (PayPal approve links carry '?token=', never the old parse's '?ref=');
> first dedicated ReconcilePayments lanes shipped (5). Also from this
> batch: the D-1 test-isolation fix (shared-renderer reset) and the
> registrar self-sufficiency fix (D-3). Current code-carrying evidence
> SUPERSEDED by the session-19 run: `51044926139` @ `dfad23a` (main
> 1204/5021 + Security 229/706 + the NEW MySQL 8.4 concurrency suite OK
> 5/525 — the settlement serialization evidence on independent
> connections/processes; gate chain 33 files / 18 namespaces / 64 tables
> / 81 FK / 111 unique / history 33/33 == inventory — the inventory grew
> 32→33 with the settlement-invariants migration; module migration count
> 25→26; F-09/F-10 closed in code, register in
> SESSION-19-EVIDENCE-LEDGER.md). Ladder
> UNCHANGED: 17 in-MVP modules CI-VERIFIED, Engagement N/A — POST-MVP,
> COMPLETE = 0; DEC-IDR-PAYMENT-ROUTE stays OPEN.

> **Session-17 update** (2026-12-22, ADR-0025 — the F-1 remedial code
> batch): the Checkout/Payment rows' IDR-flow notes are refreshed —
> an unsupported provider x currency route is now refused at the
> PRE-ORDER preflight (no order row, no payment attempt, buyer-safe
> domain message), superseding the session-16 "order placed then
> payment refused" observation. Current code-carrying evidence run:
> `50965150340` @ `9d498ce` (1186/4933 + Security 228/701; gates
> 31/18/64/81/109 unchanged; the 3 intermediate session-17 failing
> runs are honest history — see PROGRESS session 17). Ladder
> UNCHANGED: 17 in-MVP modules CI-VERIFIED, Engagement N/A —
> POST-MVP, COMPLETE = 0; DEC-IDR-PAYMENT-ROUTE stays OPEN.
>
> **Owner order**: "MODULE COMPLETION AUDIT — FONTMARKET" (2026-12-22).
> **Session-15 update** under the owner order "Fontmarket — Owner
> Decisions, Production Integration & Release Readiness" (2026-12-22):
> DEC-006 = PayPal, storage = AWS S3 + local ClamAV, currencies =
> IDR/USD — REAL adapters landed (ADR-0021..0024) behind the frozen
> seams. Rows for Payment / Asset / Delivery / Finance / Settings are
> updated below (§1 rows + §2 details).
> **Session-16 reconciliation** (owner order "Session 16 Audit
> Reconciliation & Evidence Consistency", 2026-12-22): every row and
> citation re-verified against the CURRENT code and CI results; the
> stale session-14 §2 wording for Asset/Payment/Delivery below was
> reconciled to the landed adapters (corrections C-4..C-10 in
> `docs/audit/SESSION-16-RECONCILIATION.md`); baseline runs refreshed.
> Dimension D for Payment/Asset carries real adapter CODE with
> MOCK-CONTRACT tests (explicitly labeled) — which is still NOT
> provider integration: sandbox/live evidence remains owner-gated
> (docs/audit/EXTERNAL-INTEGRATION-PLAN.md; OWNER-VERIFICATION-CHECKLIST
> §B–§D). Session-15 code baseline: `1173b12` + CI-fix/docs `359fc72`
> (runs recorded in docs/PROGRESS.md session 15).
>
> **Current audit baseline (session 16, fetched fresh)**: repository
> main @ `236b1b9` (tip; doc-only commits after the code batch:
> `f4bb30f`/`d9ca847`/`236b1b9`). Code-carrying evidence run
> **`50946738866`** (`359fc72`, `success`: main suite **1165 tests /
> 4837 assertions / 0E/0F on MySQL 8.4**, Security testsuite
> **212/634**, composer audit exit 0, migration gate chain green —
> 31 files / 18 namespaces / 64 tables / 81 FK / 109 unique /
> history==inventory — vite build green); tip runs green:
> `50948915449` (`236b1b9`) and `50948133492` (`d9ca847`) re-execute
> the identical suite (doc-only commits are NOT counted as evidence
> for new application tests). The single recorded failure
> `50945591405` (`1173b12`, 6 clamd lanes) is kept as honest history.
> **Historical (session-14) evidence runs** — `50932609291` (`497e2ec`,
> tip re-run) and `50930673550` (`6b4d3e8`, 1093/4637 + Security
> 209/625) — remain valid history for the session-14 audit text below
> and are superseded as CURRENT evidence by the runs above; flow-matrix
> ingest-baseline `50824470965` (`24c1842`, 1075/4563) unchanged.
> **Method**: code-level inspection (routes → controllers → application
> commands/queries → domain → infrastructure → migrations), NOT directory or
> class existence; every flow traced entry-point → persistence → side
> effects; tests matched per flow and verified as members of the CI suites
> that ran green above. Authoritative requirement source: `docs/PRD-v2.2.md`
> + approved PO decisions (ADR-0019 coupon core, WAV-01/02 waivers) + ADR
> register `docs/ADR/`.
>
> **Completion policy (user-specified, enforced)**: a module is COMPLETE only
> when required behavior is *proven* — code + business flows meeting PRD
> acceptance, tests green in CI, real provider integration verified where
> applicable, credentials safely configured, staging/production checks
> passed, and owner approval recorded. Green CI alone NEVER implies COMPLETE.
> Post-MVP modules are "N/A — POST-MVP", never COMPLETE. Deferred provider
> integrations are "BLOCKED — OWNER-GATED", never COMPLETE.

## 1. Summary matrix (18 modules × six dimensions)

Dimension keys: A = code completeness, B = business-flow completeness,
C = test coverage, D = provider integration, E = credentials,
F = production readiness. Statuses use ONLY the audit vocabulary
(`VERIFIED-CI` / `TEST-PRESENT` / `CODE-ONLY` / `MANUAL-REQUIRED` /
`BLOCKED` / `TBD` / `N/A` / `MISSING`); overall status uses ONLY the module
ladder (`SCAFFOLDED` / `IMPLEMENTED` / `TESTED` / `CI-VERIFIED` /
`INTEGRATION-VERIFIED` / `STAGING-VERIFIED` / `OWNER-VERIFIED` / `COMPLETE`).

| Module | A Code | B Business flow | C Tests | D Provider | E Credentials | F Prod-readiness | Overall | Primary blocker / owner action |
|---|---|---|---|---|---|---|---|---|
| Identity | VERIFIED-CI | VERIFIED-CI | VERIFIED-CI | TEST-PRESENT (auth: Shield real; email: Null sender) | N/A — module owns no secret; rides platform SMTP | MANUAL-REQUIRED | **CI-VERIFIED** | W1 owner half: MFA E2E enrollment, staging header/cookie verification, secret scanning |
| Creator | VERIFIED-CI | VERIFIED-CI (payout EXECUTION = Finance) | VERIFIED-CI | N/A — no external provider in module scope | N/A — payout info stored encrypted-at-rest only | MANUAL-REQUIRED | **CI-VERIFIED** | KYC policy DEC-014; payout execution gated on Finance DEC-011 |
| License | VERIFIED-CI | TBD on revocation/taxonomy policy (DEC-012/013) | VERIFIED-CI | N/A — no external provider | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | Owner ratifies DEC-012 refund/revocation + DEC-013 taxonomy; no policy invented in code |
| Catalog | VERIFIED-CI | VERIFIED-CI | VERIFIED-CI | N/A — reads own DB; no provider | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | Owner: moderation ops + staging pagination/cache verification (W2) |
| Asset | VERIFIED-CI | VERIFIED-CI (lifecycle w/ fakes + fail-closed scanner policy lane) | VERIFIED-CI | PARTIAL-MOCK — real S3 SigV4 adapter (ADR-0022; signer proven by cross-implementation vectors) + real clamd scanner adapter (ADR-0023; protocol-level mock); live S3 + real ClamAV evidence owner-gated | CREDENTIALS-NAMED — `asset.s3.*` set owner-gated; `asset.clamd.*` (non-secret) + daemon owner-provisioned | MANUAL-REQUIRED | **CI-VERIFIED** (real adapter code; NOT integration-verified) | Owner: S3 + ClamAV drills (EXTERNAL-INTEGRATION-PLAN §2–§3); posture flag removal via `asset.storageAdapter=s3` + `asset.scanner=clamd` |
| Search | VERIFIED-CI | VERIFIED-CI | VERIFIED-CI | VERIFIED-CI (MySQL FULLTEXT adapter is the REAL MVP engine; SQLite LIKE fallback for tests) | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | Owner: staging relevance/perf review (W2); engine swap seam documented (ADR-0009) |
| Cart | VERIFIED-CI | VERIFIED-CI | VERIFIED-CI | N/A | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | Owner: production-MySQL repricing/concurrency verification |
| Order | VERIFIED-CI | TBD on refund policy subset (DEC-012) | VERIFIED-CI | N/A | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | Refund policy rides DEC-012 (Finance/Payment) |
| Checkout | VERIFIED-CI | TBD on guest checkout (DEC-009; auth-only enforced) | VERIFIED-CI (session-17: pre-order payment-route preflight + buyer-safe refusal vocabulary, full-stack HTTP lane) | N/A — gateway handoff is Payment's | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | DEC-009 ratification; real-gateway handoff rides Payment |
| Payment | VERIFIED-CI | VERIFIED-CI (fake-gateway harness; PayPal USD path implemented; session-19: webhook + reconciliation settle through ONE serialized protocol — attempt-row FOR UPDATE lock + canonical re-read + schema uniques uk_payment_transactions_attempt_id/provider_txn_id — settlement race F-10 closed with the MySQL 8.4 concurrency CI evidence (5/525); reconciliation's outcome vocabulary is commit-confirmed only (F-09); session-17 preflight: the unsupported-provider×currency route — e.g. PayPal x IDR — is refused BEFORE the order row exists (ADR-0025), buyer-safe message; DEC-IDR-PAYMENT-ROUTE TBD) | VERIFIED-CI (+23 PayPal mock-contract lanes `1173b12`; session-17: ProviderCapabilityQuery verdict matrix + Security-suite fail-closed lanes) | PARTIAL-MOCK — real PayPal adapter registered (ADR-0021; mock-labeled contract tests only; sandbox + live evidence owner-gated) | CREDENTIALS-NAMED — `payment.paypal.clientId/clientSecret/webhookId` values owner-set (sandbox first; live explicit base URL) | MANUAL-REQUIRED | **CI-VERIFIED** (real adapter code; NOT integration-verified) | Owner: PayPal sandbox drills (EXTERNAL-INTEGRATION-PLAN §1); DEC-IDR-PAYMENT-ROUTE decision for IDR orders |
| Delivery | VERIFIED-CI | VERIFIED-CI | VERIFIED-CI | PARTIAL-MOCK — presign/download contracts of the real S3 adapter proven (mock transport); private-S3 signed-URL/streaming on live storage owner-gated (W3) | rides `asset.s3.*` (owner-gated values) | MANUAL-REQUIRED | **CI-VERIFIED** (real adapter code; NOT integration-verified) | Owner: delivery presigned-URL drill on staging (EXTERNAL-INTEGRATION-PLAN §2 drill 5) |
| Finance | VERIFIED-CI | TBD on commission/payout/hold (DEC-008/010/011/012/014); currency support set now gated to IDR/USD at pricing write (ADR-0024) | VERIFIED-CI | N/A in module scope (transfer/reconciliation provider decisions remain owner TBD DEC-011) | provider credentials TBD with DEC-011 decision | MANUAL-REQUIRED | **CI-VERIFIED** | Ratify DEC-008/010/011/014; transfer provider evidence when ratified |
| Notification | VERIFIED-CI | VERIFIED-CI (fake transport) | VERIFIED-CI | TEST-PRESENT — queue/outbox real (DB driver); email transport is Null sender | **BLOCKED** — SMTP credentials owner-set at deploy | MANUAL-REQUIRED | **CI-VERIFIED** | Real SMTP deliverability + bounce/complaint + queue cron observation (W6) |
| Analytics | VERIFIED-CI | VERIFIED-CI | VERIFIED-CI | N/A — self-contained projection | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | Owner: retention/consent policy + staging instrumentation depth |
| Promotion | VERIFIED-CI | VERIFIED-CI (coupon core per ADR-0019) | VERIFIED-CI | N/A | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | Owner: first live coupon rules; campaign/referral/affiliate stay post-MVP |
| Admin | VERIFIED-CI | VERIFIED-CI | VERIFIED-CI | N/A | N/A | MANUAL-REQUIRED | **CI-VERIFIED** | Owner ops; no code-side blocker |
| Settings | VERIFIED-CI | VERIFIED-CI (vendor DB persistence suite-proven) | VERIFIED-CI | VERIFIED-CI (vendor settings package = real persistence) | N/A — by design non-secret catalog only; secrets MUST stay env/secret-manager | MANUAL-REQUIRED | **CI-VERIFIED** | Owner: production-MySQL persisted-settings verification (MySQL rides gate; phpunit lane is SQLite) |
| Engagement | VERIFIED-CI (ADR-0026 activation — §2.18: 3 controllers, 10 commands, 4 queries, 3 migrations, 5 views, 15 routes) | VERIFIED-CI (verified-purchase reviews, pre-moderation + reports; private-default wishlists with public switch) | VERIFIED-CI (4 feature classes / 25 lanes + unit/integration; §2.18 evidence run `51122232125`) | N/A — no outbound provider surface | N/A — module owns no secret | MANUAL-REQUIRED | **CI-VERIFIED (ADR-0026 activation)** | Owner: first live moderation, `engagement.reviews.moderate` grant, production-MySQL verification (§2.18 F) |

**Counts after the session-15 update + the ADR-0026 activation
reconciliation (2026-12-26; in-MVP = 17):** CI-VERIFIED = 18 (17 in-MVP
+ Engagement, activated per ADR-0026 — see §2.18; previously mis-counted
as N/A — POST-MVP)
(includes Payment/Asset/Delivery now carrying REAL adapter code with
MOCK-CONTRACT evidence — still CI-VERIFIED, NOT integration-verified);
N/A — POST-MVP = 0; COMPLETE / STAGING-VERIFIED /
OWNER-VERIFIED / INTEGRATION-VERIFIED = **0** (none has staging or owner
sign-off evidence yet — claiming so would violate the policy).
Provider-integration dimension status: Payment/Asset/Delivery =
PARTIAL-MOCK (real adapter, mock-labeled tests, owner sandbox/live
evidence pending); Finance = owner TBD (DEC-011 provider).
Credential names for Payment/Asset now DEFINED (see the credential
register); VALUES remain owner-set. Open business-decision
dimensions: **Payment (DEC-IDR-PAYMENT-ROUTE), Checkout (DEC-009),
Order/License (DEC-012/013), Finance (DEC-008/010/011/014), Creator
(KYC DEC-014), Promotion (live coupon rules)** — plus DEC-008 default
currency still TBD.

## 2. Per-module detail

Evidence shorthand: run **50946738866** = CURRENT code-carrying CI
run (`359fc72`, 1165/4837 + Security 212/634 — session-16 baseline);
run **50948915449**/`50948133492` = green tip runs at the doc-only
commits; historical session-14 runs **50930673550** (`6b4d3e8`) and
**50932609291** (`497e2ec`) are cited in the per-module C lanes below —
they remain the session-14 evidence, and every one of those lanes is a
member of the main Tests suite that re-ran green in the current run
(see §4); run **50824470965** = flow-matrix ingest baseline
(`24c1842`).

### 2.1 Identity — CI-VERIFIED

- **A Code**: 8 controllers (register/login/logout/forgot/reset/verify/
  profile/resend), 5 commands, 2 queries, Shield-based auth, 3 module
  migrations (`user_profiles`, `identity_tokens`, `email_verified_at`),
  rate-limit wiring on all auth POSTs (10/60). Routes:
  `modules/Identity/Config/Routes.php`.
- **B Business flow**: registration → email verification (single-use 24h
  tokens), login/session, forgot/reset (single-use 1h), profile update,
  creator-group grant (audited). Negative paths: bad credentials, expired
  tokens, enumeration-safe responses, throttling 429 before controller.
  PRD: AUTH-001..006. TBD: none module-owned.
- **C Tests**: 7 module lanes + shared security lanes
  (`RegisterLoginFlowTest`, `EmailVerificationFlowTest`,
  `ResetPasswordFlowTest`, `IdentityTokenPolicyTest`, `MfaPolicyTest`,
  `RateLimitFilterTest`, `CsrfProtectionTest`) — in main suite + several in
  the named Security suite (run 50930673550).
- **D Provider**: Shield (real framework, in-repo) — TEST-PRESENT as "real"
  in-process auth. Email: `EmailSenderInterface` kernel seam with
  NullEmailSender default — real SMTP is the owner's.
- **E Credentials**: none module-owned; verification email rides platform
  SMTP credentials at deploy (see MODULE-CREDENTIAL-REGISTER).
- **F Prod-readiness**: MANUAL-REQUIRED — staging login/verification
  round-trip, real SMTP, MFA enrollment E2E (W1 owner half: MfaPolicy is a
  unit-proven policy, not an enrolled-2FA proof).

### 2.2 Creator — CI-VERIFIED

- **A Code**: 5 controllers (apply/store/payout profile/admin decisions/
  public store), 4 commands (`SubmitApplication`, `DecideApplication`,
  `UpdateStore`, `SavePayoutProfile`), 2 queries, 1 migration.
- **B Business flow**: application → review → approve/reject with valid
  transitions + reviewer/reason/timestamp; public store visibility;
  payout-profile encrypted at rest. Payout EXECUTION belongs to Finance.
  PRD: CRT-001..005. TBD: KYC (DEC-014) — never invented.
- **C Tests**: 7 lanes (authz, IDOR, transitions, payout encryption, slug
  rules, migration, public visibility) — run 50930673550.
- **D Provider**: N/A — no external provider in module scope.
- **E Credentials**: N/A — payout info is encrypted-at-rest data only.
- **F Prod-readiness**: MANUAL-REQUIRED — owner ratifies KYC posture
  (DEC-014) before payout flows go live.

### 2.3 License — CI-VERIFIED (policy TBDs preserved)

- **A Code**: 2 controllers (admin templates, account library), 2 commands
  (`IssueEntitlementsForOrder`, `ChangeEntitlementStatus`), 3 queries, 2
  migrations (templates; snapshots+entitlements).
- **B Business flow**: entitlement issuance on payment success; library
  list/detail/receipt with content-hashed receipts; entitlement status
  transitions guarded. TBD: revocation/refund interplay (DEC-012) and
  taxonomy ratification (DEC-013) — templates are data-driven, no invented
  terms; status-change lane tests the transition guard, not a policy.
  PRD: LIC-001..006.
- **C Tests**: 8 lanes (library access, templates admin authz,
  entitlement repo, migration, entitlement status, issuance, template
  rules, receipt hash) — run 50930673550.
- **D Provider**: N/A. **E Credentials**: N/A.
- **F Prod-readiness**: MANUAL-REQUIRED — owner ratifies DEC-012/013.

### 2.4 Catalog — CI-VERIFIED

- **A Code**: 11 controllers (public catalog/collections/specimen; creator
  products/styles/metadata/pricing; admin taxonomy/moderation/versions/
  collections), 24 commands, 7 queries, 4 migrations (catalog tables,
  license options, collections, taxonomy-map indexes).
- **B Business flow**: product CRUD with status machine
  draft→submitted→review→published/rejected/archived (+suspension), style/
  metadata/pricing/taxonomy, versioned snapshots, moderation queue,
  specimen interaction beacon (no master-file exposure). PRD: CAT-001..009.
- **C Tests**: 25 lanes incl IDOR, moderation workflow, public visibility,
  EXPLAIN hot-set, collections, version history — run 50930673550.
- **D Provider**: N/A (self-contained DB). **E**: N/A.
- **F Prod-readiness**: MANUAL-REQUIRED — staging pagination/cache
  verification (W2) + moderation ops.

### 2.5 Asset — CI-VERIFIED (real adapters landed; live evidence owner-gated W3)

- **A Code**: 5 commands (upload intent/session complete/attach/process/
  download-request), 27 domain files (Asset, AssetVersion, UploadSession,
  ScanResult, scanner/validator/storage contracts), 20 infra files, 1
  migration, queue command `asset:process-queue`.
- **B Business flow**: upload-intent → controlled upload → validation
  (extension/MIME/magic/size/checksum) → scan → never-ready-before-scan
  (suite-proven) → quarantine/reject; preview separated from master;
  versioning + audit. PRD: STR-001..009.
- **C Tests**: 11 lanes (never-ready-before-scan, quarantine reject,
  permission gate, lifecycle-with-fakes, local adapter, validators, keys,
  status transitions, migration, batch reads) — run 50930673550.
- **D Provider**: **PARTIAL-MOCK — owner-gated live evidence (W3)**:
  `LocalFilesystemAdapter` (local/dev default), the REAL
  `S3SigV4Adapter` (ADR-0022 — pure-PHP SigV4 signer, header-auth and
  query-string presigns, content-type-bound upload URLs per STR-003,
  payload-SHA256-signed put/get/exists/delete/copy, 403 fail-closed,
  missing mandatory env throws at construction), and the REAL
  `ClamdAssetScanner` (ADR-0023 — clamd INSTREAM, exact-`stream: OK`
  clean verdict, FOUND → REJECTED, unavailable/timeout/garbage →
  `ScannerUnavailable`) — both env-selected via `AdapterSelection`
  (`asset.storageAdapter=local|s3`, `asset.scanner=noop|clamd`; raw-env,
  boot-order-safe; `Services::register()` binds the selected classes).
  `S3SigV4UnavailableAdapter` is retained ONLY as the fail-closed
  presign stand-in while storage stays local; `NoopAssetScanner` is
  the dev default. With s3+clamd selected, production posture is SAFE
  without `FONTMARKET_ACK_UNSAFE_POSTURE` (`ProductionPostureGuardTest`
  proves). Mock-labeled contract lanes: `S3SigV4AdapterTest` (18) +
  `S3SigV4SignerVectorTest` (cross-implementation vectors) +
  `ClamdAssetScannerTest` (protocol-level fake clamd) — NOT provider
  integration; live S3 + real ClamAV evidence owner-gated.
- **E Credentials**: **CREDENTIALS-NAMED — OWNER-SET VALUES** —
  `asset.s3.bucket/region/accessKeyId/secretAccessKey` (+ optional
  endpoint/pathStyle/useHttp) and `asset.clamd.host/port/socket/
  timeoutSeconds` (non-secret endpoint; the daemon itself is
  owner-provisioned infrastructure) — names DEFINED by the landed
  adapters (ADR-0022/0023; credential register); values owner-set at
  deploy.
- **F Prod-readiness**: MANUAL-REQUIRED — W3 real S3/AV + posture flag
  removal day.

### 2.6 Search — CI-VERIFIED

- **A Code**: 1 controller, 1 query, `MySqlFulltextSearchAdapter` (REAL
  MySQL MATCH…AGAINST over the catalog FULLTEXT index + tag EXISTS…LIKE;
  LIKE fallback for non-MySQL test connection), `SearchAdapterInterface`
  seam for a future engine swap (ADR-0009), 0 migrations (N/A — reads the
  Catalog published projection; documented in module + audit packs).
- **B Business flow**: query → sanitized term → filters/sort/pagination
  (PageRequest) → projection read → `SearchPerformed` event; suggest
  endpoint. PRD: SRC-001..005.
- **C Tests**: 8 lanes (results page feature, fake-adapter integration,
  criteria/filters/term units, sanitization, event, filter composition) —
  run 50930673550.
- **D Provider**: VERIFIED-CI — the MVP "provider" is the DB itself; the
  real MySQL FULLTEXT branch executes on the CI MySQL lane.
- **E Credentials**: N/A.
- **F Prod-readiness**: MANUAL-REQUIRED — staging relevance/perf review
  (W2 owner half); swap-to-dedicated-engine remains a documented seam.

### 2.7 Cart — CI-VERIFIED

- **A Code**: 1 controller, 5 commands (add/update/remove/clear/cleanup),
  1 query, 1 migration + CLI `cart:cleanup` (scheduler daily 03:00).
- **B Business flow**: add/update/remove/clear with product/price
  projection freeze; expiry cleanup. PRD: CHK rows (cart half).
- **C Tests**: 6 lanes — run 50930673550. **D/E**: N/A.
- **F Prod-readiness**: MANUAL-REQUIRED — owner production-MySQL
  repricing/concurrency verification (per previous-audit note, retained).

### 2.8 Order — CI-VERIFIED (refund-policy TBD rides Payment/Finance)

- **A Code**: 1 controller, 2 commands (`PlaceOrder`, `ExpireOrders`),
  2 queries, 2 migrations (order tables; coupon snapshot column —
  cross-module schema respects table ownership), scheduler `order:expire`
  every 5 min.
- **B Business flow**: placement (price snapshot, coupon slot), status
  machine + history, expiry. Refund = policy TBD (DEC-012), mechanism
  tested under Finance/Payment lanes. PRD: PAY order rows.
- **C Tests**: 6 lanes incl `OrderListExplainPlanTest` — run 50930673550.
- **D/E**: N/A. **F**: MANUAL-REQUIRED.

### 2.9 Checkout — CI-VERIFIED (guest-checkout TBD)

- **A Code**: 1 controller, 5 commands (initiate/confirm/apply-coupon/
  remove-coupon/abandon), 1 query, 3 migrations (sessions, order FK,
  coupon code column), rate-limit on confirm (10/60), scheduler
  `checkout:expire-sessions` every 15 min.
- **B Business flow**: cart → session initiate (double-submit guarded) →
  coupon evaluate (frozen read) → confirm → order placement + handoff;
  abandon/expire. Authenticated-only is the enforced safe subset; guest
  checkout = DEC-009 TBD (recorded in module, not decided by code).
- **C Tests**: 8 lanes (access, coupon flow feature, repository, coupon
  commands, session status, confirm+coupon, initiate) — run 50930673550.
- **D**: N/A — gateway handoff is Payment's. **E**: N/A.
- **F Prod-readiness**: MANUAL-REQUIRED — DEC-009 ratification + real
  gateway handoff rides Payment.

### 2.10 Payment — CI-VERIFIED (fake harness + real PayPal adapter, integration owner-gated)

- **A Code**: 2 controllers (Webhook, Sandbox), 4 commands (`InitiatePayment`,
  `ProcessWebhook`, `ProcessRefund`, `ReconcilePayments` + CLI
  `payment:reconcile` hourly), 2 queries, 1 migration; webhook surface
  CSRF-exempt but signature-gated.
- **B Business flow**: initiate → hosted payment → webhook (signature-verified)
  → idempotent processing (webhook_events dedupe) → payment
  machine transitions → order settlement + entitlement trigger; refund
  mechanism; reconciliation sweep. PRD: PAY-001..007. Fake-gateway
  harness (HMAC-SHA256 over raw body, `payment.fakeWebhookSecret`,
  constant-time compare) covers the mechanism; the PayPal USD path is
  implemented for real (Orders-v2 CAPTURE, server-verified amounts,
  official webhook verification) while the **IDR path fails closed at
  the adapter** (PayPal's REST list — DEC-IDR-PAYMENT-ROUTE TBD):
  an IDR order is placed, payment initiation refuses, the order stays
  unpaid (see SESSION-16-RECONCILIATION §5). Business TBDs:
  DEC-IDR-PAYMENT-ROUTE + refund/settlement policies (DEC-012) —
  harness proves mechanism, never policy.
- **C Tests**: 8 lanes (webhook route — incl unsigned 401, fake HMAC,
  process-webhook idempotency/out-of-order, payment machine, refund,
  status query, initiate, migration) + **23 MOCK-labeled PayPal
  contract lanes** (`PayPalGatewayTest`, session 15) — executed in the
  main suite of run `50946738866` (historical session-14 run:
  50930673550); WebhookRouteTest + FakeGatewayHmacTest +
  ProcessWebhookTest also in the Security suite.
- **D Provider**: **PARTIAL-MOCK — owner-gated (ADR-0021; DEC-006 CLOSED
  = PayPal)**: `DatabaseProvider::paymentGateway()` registers `fake`
  (`FakePaymentGateway`) AND `paypal`
  (`PayPalPaymentGateway::fromEnvironment()` — real Orders-v2 CAPTURE
  creation with `PayPal-Request-Id` idempotency, `statusFor`
  reconciliation, captures refund, webhook verification through
  PayPal's OFFICIAL verify-webhook-signature service, OAuth2
  client-credentials token cache, cURL transport with TLS
  verification/timeouts/HTTPS-only, sandbox-default base URL,
  unconfigured credentials fail closed). Any other `payment.provider`
  value still throws `GatewayUnavailable` (fail-closed). Tests are
  MOCK-labeled contract proofs over a scripted transport — NOT
  provider integration; sandbox + live evidence is owner-gated
  (EXTERNAL-INTEGRATION-PLAN §1, checklist §B1/§B2).
- **E Credentials**: **CREDENTIALS-NAMED — OWNER-SET VALUES** —
  `payment.paypal.clientId/clientSecret/webhookId/apiBaseUrl` (ADR-0021;
  sandbox first, live is an explicit base-URL change);
  `payment.fakeWebhookSecret` is dev/test-only (default 'dev-secret').
- **F Prod-readiness**: MANUAL-REQUIRED — sandbox, settlement, refund and
  webhook signature proof on the real provider (W4 owner set) +
  DEC-IDR-PAYMENT-ROUTE decision.

### 2.11 Delivery — CI-VERIFIED (real S3 seam landed; live storage evidence owner-gated W3)

- **A Code**: 1 controller (request + latest stream), 2 commands
  (`RequestDownload`, `RedeemGrant`), 3 queries, 1 migration, rate-limit
  20/60 per entitlement path, scheduler `delivery:expire-grants`.
- **B Business flow**: entitlement authorization → download grant
  (bounded, redeem-counted) → stream via storage adapter; denial arms emit
  `delivery.download_failed`. PRD: STR download rows.
- **C Tests**: 6 lanes (access, repository, entitlement authz, grant
  status, redeem, request) — run 50930673550.
- **D Provider**: **PARTIAL-MOCK — owner-gated live evidence (W3)**:
  streaming/signed URLs ride the SAME storage seam, which now resolves
  to the REAL `S3SigV4Adapter` when `asset.storageAdapter=s3`
  (presigned GET with TTL + payload-signed operations — proven by the
  mock-transport lanes); the local adapter remains the dev/test
  default; live private-bucket delivery evidence is owner staging work
  (W3, EXTERNAL-INTEGRATION-PLAN §2 drill 5).
- **E Credentials**: rides the named `asset.s3.*` set — values
  owner-set at deploy (credential register).
- **F Prod-readiness**: MANUAL-REQUIRED.

### 2.12 Finance — CI-VERIFIED (policy TBDs preserved)

- **A Code**: 2 controllers (creator sales, admin finance), 7 commands
  (`RecordOrderSettlement`, `RecordRefundAdjustment`, `RequestPayout`,
  `ApprovePayout`, `ProcessPayout`, `ReconcilePayouts`,
  `GenerateCreatorStatement`), 3 queries, 1 migration; commission rules
  table EMPTY by default (DEC-010 posture — no invented rates).
- **B Business flow**: settlement recording (per-item payables,
  platform-funded coupon discount leaves creator payables untouched),
  refund adjustments, payout request→approve→process machine with
  concurrency guards, reconciliation, statements. PRD: FIN-001..006.
  Business TBDs: DEC-008 (currency default), DEC-010 (commission model),
  DEC-011 (schedule/minimum/hold), DEC-012 (refund/revocation), DEC-014
  (KYC/withholding).
- **C Tests**: 7 lanes (access, repository integration, payable
  computation, payout machine, settlement, refund adjustment, request
  payout) — run 50930673550.
- **D Provider**: **BLOCKED** — external transfer/reconciliation needs
  the real provider (owner evidence).
- **E Credentials**: **BLOCKED** — provider credentials TBD (DEC-011
  schedule + provider choice).
- **F Prod-readiness**: MANUAL-REQUIRED — TBD ratifications first.

### 2.13 Notification — CI-VERIFIED (transport owner-gated)

- **A Code**: 1 controller (admin templates), 2 commands (template CRUD +
  `OutboxProcessCommand` CLI `outbox:process` every minute), 1 migration
  (templates, attempts, outbox events).
- **B Business flow**: template admin CRUD → dispatch enqueue → outbox
  atomic with business transaction (ADR-0011) → worker processing with
  retry/attempt recording. Queue = codeigniter4/queue database driver
  (ADR-0004) — REAL in-repo persistence, not a fake.
- **C Tests**: 6 lanes (admin access, outbox repo, database outbox,
  dispatch email, outbox processor, template mapping) — run 50930673550.
- **D Provider**: TEST-PRESENT — email transport is the kernel
  `emailSender` seam with NullEmailSender fallback; real SMTP deliverability
  (bounce/complaint) is owner staging.
- **E Credentials**: **BLOCKED** — SMTP credentials owner-set at deploy.
- **F Prod-readiness**: MANUAL-REQUIRED — cron wiring observation (W6),
  deliverability verification.

### 2.14 Analytics — CI-VERIFIED

- **A Code**: 2 controllers (dashboard, funnel report), CLI
  `PruneAnalyticsCommand` (scheduler daily 04:00), 2 queries, 1 migration;
  14 PRD-minimum event names suite-proven emitted
  (`MinimumEventCoverageTest`).
- **B Business flow**: recorder (actor/correlation extraction) →
  dashboard aggregates; 6-step volume funnel + day series; retention prune
  (batched, index-proven). PRD: ANA rows. Sessionless volume funnel is a
  documented honest scope note (no session stitching).
- **C Tests**: 11 lanes (access, funnel page, funnel report, EXPLAIN,
  repository, limit, recorder, coverage, name map, prune, actor
  extraction) — run 50930673550.
- **D Provider**: N/A — self-contained projection. **E**: N/A.
- **F Prod-readiness**: MANUAL-REQUIRED — retention/consent policy +
  staging instrumentation depth (owner).

### 2.15 Promotion — CI-VERIFIED (ADR-0019 scope)

- **A Code**: 1 controller (admin coupons), 5 commands (create/update/
  evaluate/record-redemption/set-active), 1 query, 1 migration.
- **B Business flow**: admin coupon CRUD + activation; checkout seam:
  evaluate (pure read, inactive == unknown to prevent enumeration) →
  redemption slot consumed at order placement (UNIQUE(order_id) ledger
  row) — platform-funded discount per ADR-0019; campaign pages,
  abandoned-cart mail, referral/affiliate stay POST-MVP. PRD: MKT subset
  per ADR-0019.
- **C Tests**: 3 module lanes + checkout coupon feature lanes
  (`CheckoutCouponFlowTest` etc.) — run 50930673550.
- **D Provider**: N/A. **E**: N/A.
- **F Prod-readiness**: MANUAL-REQUIRED — owner sets first live coupon
  rules; production-MySQL concurrency verification (race lane is
  integration-green; previous-audit note retained).

### 2.16 Admin — CI-VERIFIED

- **A Code**: 3 controllers (dashboard, audit, users monitor), 2 queries,
  4 domain files, 1 migration (audit logs); audit-log ownership per
  ADR-0012.
- **B Business flow**: RBAC-gated read surfaces; audit writer (actor,
  action, target, timestamp, reason, redacted diff); users monitor;
  stable-tie pagination lane. Read/monitor-focused by design — no generic
  audit CRUD.
- **C Tests**: 7 lanes — run 50930673550.
- **D/E**: N/A. **F Prod-readiness**: MANUAL-REQUIRED — owner ops.

### 2.17 Settings — CI-VERIFIED

- **A Code**: 1 controller, `SettingsService` + admin query + contracts,
  `ArraySettingStore` (tests) + `VendorSettingStore` (real persistence via
  codeigniter4/settings `DatabaseHandler`), typed catalog
  (`SettingsCatalog` — non-secret keys only). Module owns no migration by
  design (N/A — the vendor package's own `settings` migration applies via
  the same `migrate --all` gate chain).
- **B Business flow**: admin read/write typed settings with catalog
  validation + audit row + cache invalidation; `Marketplace.*` context
  keys; persistence restart semantics suite-proven
  (`SettingsDatabasePersistenceTest`, session 13).
- **C Tests**: 4 lanes (access, catalog, service, DB persistence) — run
  50930673550; MySQL-specific proof rides the CI migration gate (phpunit
  lane is SQLite by design).
- **D Provider**: VERIFIED-CI — the vendor settings package is a real
  in-repo persistence provider.
- **E Credentials**: N/A — by design a non-secret catalog; secrets MUST
  remain env/secret-manager (suite-enforced boundary).
- **F Prod-readiness**: MANUAL-REQUIRED — owner verifies persisted
  settings on production MySQL.

### 2.18 Engagement — CI-VERIFIED (ADR-0026 activation)

- **A Code**: 3 controllers (reviews / wishlists / admin moderation),
  10 commands (submit/update-own/delete-own/report/moderate/
  moderate-report/create-wishlist/add-item/remove-item/
  update-visibility), 4 queries (review/wishlist/admin + eligibility
  adapter), 3 migrations (reviews; wishlists+wishlist_items;
  review_reports), 5 views (storefront reviews, account wishlists,
  public collection, admin queue + detail).
- **B Business flow**: verified-purchase review submission (License
  entitlement seam — ACTIVE entitlement for the product only) →
  pre-moderation (pending → approved/rejected; approved → suspended →
  approved; owner edits only pending; soft delete preserves evidence) →
  public listing + computed rating summary (never materialized);
  reports (one per review/reporter, never auto-suspending) resolved
  explicitly by moderators; wishlists private-default with a
  public-collection switch and pure-reference items (Catalog seam
  cards, live). PRD: ENG subset per ADR-0026; review replies,
  incentivized reviews, social feeds stay POST-MVP.
- **C Tests**: unit (status machine, entities, commands with in-memory
  fakes) + integration (repository constraints/queues) + feature
  (public page visibility, verified-purchase gate, IDOR floors,
  wishlist flow, moderation surface) + architecture guards
  (MigrationInventoryTest 29 migrations, cache-guard list).
  Evidence: CI run 51122232125 (commit c6959ad, 2026-12-22) — main
  suite 1295 tests / 5265 assertions green, security harness 229/706
  green, MySQL 8.4 concurrency suite green; four earlier runs
  (51112298970, 51115051019, 51118893412, 51120923750) drove the fix
  loop (PSR-4 prefix registration, eligibility-adapter ParseError,
  staging FK/unique discipline, guest-lane assertions).
- **D Provider**: N/A. **E**: N/A — no outbound provider surface.
- **F Prod-readiness**: MANUAL-REQUIRED — owner moderates the first
  live reviews (queue UX), activates the engagement.reviews.moderate
  grant for real moderator accounts, and verifies production-MySQL
  behavior (SQLite evidence is the test lane, not production proof).

## 3. Discrepancies vs previous audit documents (procedure step 10)

Previous docs = `docs/audit/implementation/MODULE-EVIDENCE.csv` (authored
at 24c1842, BEFORE session-13 execution) and the flow pack. Current
source = `497e2ec`. Recorded supersessions (historical docs left in place,
never rewritten):

1. **Settings row BLOCKED → superseded on the persistence half**: the pack
   said "No Settings-owned migration found… verify persistence" — W5
   (session 13) answered it: vendor `settings` table + real
   `DatabaseHandler` driven by `SettingsDatabasePersistenceTest` (run
   50930673550). Owner half (production-MySQL verification) remains.
2. **Rate limiting absent → closed by ADR-0020 (session 13)**: the
   handoff pack's SECURITY-HARNESS gap is now wired on 8 surfaces with
   `RateLimitFilterTest` (429/Retry-After/controller-unreached) in the
   named Security CI step.
3. **Search row "tested over fake adapter; actual full-text engine…
   require staging" → partially superseded**: the REAL
   `MySqlFulltextSearchAdapter` (MATCH…AGAINST) exists and executes on the
   CI MySQL lane; the fake-adapter lanes cover the seam. Staging
   relevance/perf review remains owner work (retained).
4. **Engagement row "MISSING" → formally re-vocabularied**: the pack's
   MISSING predates the formal disposition; the designed placeholder is
   recorded as `N/A — POST-MVP` per the user's status vocabulary
   (nothing new was implemented; no history rewritten).
   [SUPERSEDED 2026-12-23 by ADR-0026: the module was activated and
   implemented — see §2.18, CI-VERIFIED with activation evidence run
   `51122232125`; recorded in the 2026-12-26 Batch E reconciliation.]
5. **Payment "Midtrans/Xendit adapters are config-selectable" (SDD ledger
   ADR-0006 row wording) vs code**: the adapter registry match registers
   the fake gateway and threw `GatewayUnavailable` for every other
   provider id — the seam was config-selectable, but no real adapter was
   shipped AT THE SESSION-14 BASELINE. Audit recorded the stricter code
   truth. **SUPERSEDED session 15/16**: `PayPalPaymentGateway` is now
   registered behind the seam (ADR-0021 — see §2.10 and §5); ADR-0006 is
   marked SUPERSEDED in the SDD ledger.
6. Owner-side statuses (W1/W2/W3/W4/W6, WAV-01) are **preserved
   unchanged** — no owner task marked complete.

## 4. Evidence links

- CI runs (current baseline, session 16): `50946738866` (`359fc72`,
  code-carrying) · `50948915449` (`236b1b9`, tip) · `50948133492`
  (`d9ca847`) · failed `50945591405` (`1173b12`) kept as history.
  Historical session-14 runs: `50930673550` (`6b4d3e8`) ·
  `50932609291` (`497e2ec`) · flow-matrix ingest baseline
  `50824470965` (`24c1842`).
- Requirement mapping: `docs/TRACEABILITY.md` (59 PRD rows, CI-passed tier).
- Decisions/TBDs: `docs/SDD_LEDGER.md` §2 (DEC-001..019 register +
  session-15 closures and DEC-IDR-PAYMENT-ROUTE).
- Owner gates: `docs/runbooks/WAV-01-HANDOFF.md` (canonical) +
  `docs/audit/OWNER-VERIFICATION-CHECKLIST.md` (session 15).
- Flows: `docs/audit/MODULE-FLOW-ACCEPTANCE.csv` (session-16 evidence
  refresh: all rows cite the current code-carrying run).
- Credentials: `docs/audit/MODULE-CREDENTIAL-REGISTER.md`.
- Release conditions: `docs/audit/MODULE-RELEASE-GATES.md`.
- Server-side validation evidence: `docs/audit/SERVER-SIDE-VALIDATION-MATRIX.md`.
- External integration procedures: `docs/audit/EXTERNAL-INTEGRATION-PLAN.md`.
- Session-16 reconciliation report: `docs/audit/SESSION-16-RECONCILIATION.md`
  (baseline re-establishment, every correction, IDR/USD flow findings,
  missing-tests list).

## 5. Session-15 delta (supersedes the affected session-14 rows only)

| Item | Session-14 status | Session-15 status | Evidence |
|---|---|---|---|
| DEC-006 provider | BLOCKED (TBD) | **CLOSED: PayPal** — real adapter behind the frozen seam; mock-contract tests; sandbox/live owner-gated | ADR-0021; `modules/Payment/Infrastructure/Adapters/PayPal/*`; `PayPalGatewayTest` (23 lanes, MOCK-labeled) |
| PayPal IDR capability | unknown | **CHECKED**: PayPal's official REST currency list excludes IDR → IDR orders fail closed; **DEC-IDR-PAYMENT-ROUTE opened** (owner decision) | developer.paypal.com/api/codes/currency (2026-11-25) checked 2026-12-22; `UnsupportedCurrency::forProvider` lanes |
| Storage provider | BLOCKED (TBD) | **CLOSED: AWS S3** — pure-PHP SigV4 adapter + transport seam; signer proven by cross-implementation vectors | ADR-0022; `S3SigV4SignerVectorTest`; `S3SigV4AdapterTest` (MOCK) |
| AV engine | BLOCKED (TBD) | **CLOSED: ClamAV clamd** — INSTREAM adapter, fail-closed policy, pipeline quarantine lane | ADR-0023; `ClamdAssetScannerTest` (protocol-level mock); `UploadLifecycleWithFakesTest` unavailable-scanner lane |
| Currencies | no single allowlist | **IDR/USD closed set** enforced at 5 write gates; Money precision defect fixed (V-2) | ADR-0024; `SupportedCurrenciesTest` + checkout/payment/settings lanes |
| Webhook header passthrough | hard-coded X-Fake-Signature | **FULL header map forwarded** (defect V-1 fixed) | `WebhookRouteTest` passthrough lanes |
| Posture flag | required while adapters deferred | `asset.storageAdapter=s3` + `asset.scanner=clamd` make production posture SAFE — flag removable mechanically | `ProductionPostureGuardTest::testProductionWithEnvSelectedRealAdaptersPasses` |
| Webhook throttling note | deferred with DEC-006 | stays deferred (PayPal retries webhooks up to 3 days; throttling would fight retries) — documented, no change | SDD_LEDGER risk register note |

Status vocabulary note: PARTIAL-MOCK and CREDENTIALS-NAMED are used
ONLY in dimension cells to carry the real meaning of "adapter code +
labeled mock tests + owner-gated evidence"; the module LADDER status
stays CI-VERIFIED — nothing is promoted without the owner evidence
named in OWNER-VERIFICATION-CHECKLIST §B–§D.

## 6. Session-16 reconciliation delta (this file)

| Item | Before (as left by session-14 text) | After (session 16) |
|---|---|---|
| Header baseline | session-14 runs presented as current | current baseline = `50946738866` @ `359fc72` (1165/4837 + Security 212/634); session-14 runs re-labeled historical (C-4) |
| §2.5 Asset D/E | "only LocalFilesystemAdapter / S3SigV4UnavailableAdapter / NoopAssetScanner; names to be defined" | real S3SigV4Adapter + ClamdAssetScanner env-selected; names DEFINED, values owner-set (C-5/C-6) |
| §2.10 Payment D/E | "registers ONLY FakePaymentGateway; NO real provider adapter exists" | fake AND paypal registered; PayPalPaymentGateway real (ADR-0021); names DEFINED (C-7/C-8) |
| §2.11 Delivery D/E | "local adapter in dev/test; rides the W3 set" | seam resolves to real S3SigV4Adapter when selected; named asset.s3.* set (C-9) |
| §3 item 5 | unmarked stale "no real adapter shipped" | annotated SUPERSEDED session 15/16 (C-10) |
| IDR payment behavior | described only at adapter level | order-placed-then-refused flow documented (SESSION-16-RECONCILIATION §5; buyer-facing generic-flash finding F-1 recorded, deliberately not changed — tied to DEC-IDR-PAYMENT-ROUTE) |

Full correction register: `docs/audit/SESSION-16-RECONCILIATION.md` §2
(C-1..C-18). Ladder unchanged: 17 CI-VERIFIED + Engagement N/A —
POST-MVP; COMPLETE = 0.
