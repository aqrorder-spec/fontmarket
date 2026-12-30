# FontMarket — 28-Domain Completion, Commerce E2E, and Demo/Live-Site Work Order

**Repository:** `aqrorder-spec/fontmarket`  
**Target branch:** `main`  
**Baseline inspected:** remote `main` at `d7c08988e32dea343d2c1a1b29e10136180d0e0c` (2026-12-30)  
**Code-carrying baseline for the latest verified CI evidence:** `6d45b6106231ac0ba35155149956862d3babffbf`  
**Document type:** agent execution work order / audit contract  
**Priority:** P0 for scope truth + commerce golden-path E2E; P1 for domain architecture gaps and browser/live-site readiness.

---

## 0. Mission

Execute a repository-wide completion pass that answers and closes these distinct questions:

1. Are all **28 target domains** from the architecture source of truth represented, implemented, intentionally deferred, or explicitly rejected with an owner-approved decision?
2. Are the existing **18 standalone module roots** complete for their agreed scope, with domain behavior, real production wiring, persistence, authorization, and cross-module contracts proven?
3. Is at least one full **Commerce Golden Path** executed through the real application composition and test database, from published catalog item to authorized buyer download, including Payment, Order, Finance, License, Delivery, Notification/Outbox, and Analytics where applicable?
4. Does an Agent Browser smoke suite, with selective VLM visual checkpoints, prove the actual rendered application in a deployed staging environment?
5. Is a public demo or production live-site actually deployed and independently verifiable, rather than merely buildable or runnable with `php spark serve`?

The result must be evidence-backed. Do not equate module-root existence, test-file existence, green PHPUnit, successful Vite compilation, or a local HTTP rehearsal with full domain completion or a live site.

## 1. Non-negotiable scope semantics

### 1.1 The 28 target domains are the scope denominator

The architecture target is **28 domains**. The repository inventory found **18 standalone module roots** at the inspected baseline. Therefore:

- `18 module roots` means 18 standalone domain implementations were discovered.
- `28 target domains` means the architecture's target scope.
- The ten domains without a standalone root must remain visible in all scope dashboards and completion reports.
- The fact that the per-module deep-audit series for all *present* roots was declared complete does **not** mean all 28 target domains are implemented.
- Never report `28/28 complete`, `all modules complete`, or equivalent unless every domain has an explicit accepted disposition and every required implementation/evidence gate is met.

### 1.2 Separate the status dimensions

Every domain must have these independent fields:

| Dimension | Meaning |
|---|---|
| `scope_status` | `MVP_REQUIRED`, `POST_MVP`, `OWNER_DECISION_REQUIRED`, `OUT_OF_SCOPE_APPROVED`, `UNKNOWN` |
| `implementation_status` | `IMPLEMENTED`, `PARTIAL`, `NO_ROOT`, `CROSS_CUTTING_ONLY`, `NOT_STARTED` |
| `agent_evidence_status` | `NOT_RUN`, `TEST_PRESENT`, `LOCAL_PASS`, `CI_PASS`, `BLOCKED`, `FAIL` |
| `production_status` | `NOT_REQUIRED`, `OWNER_PENDING`, `STAGING_VERIFIED`, `PRODUCTION_VERIFIED`, `BLOCKED` |
| `architecture_status` | `CONFORMANT`, `DRIFT`, `EXCEPTION_APPROVED`, `NOT_REVIEWED` |
| `business_policy_status` | `DECIDED`, `OPEN`, `NOT_APPLICABLE` |

Do not collapse these fields into a single `complete` boolean. A domain can be `IMPLEMENTED + CI_PASS + OWNER_PENDING` and must not be called production-complete.

### 1.3 Evidence tier vocabulary

Use these terms consistently:

- `AUTHORED`: code or test file exists; no execution evidence.
- `TEST_PRESENT`: one or more tests exist, but they do not prove the full intended behavior or wiring.
- `LOCAL_PASS`: exact test command passed locally against a named engine/adapter.
- `CI_PASS`: exact SHA has a successful named CI job, with logs/artifacts proving the lane ran.
- `INTEGRATION_PASS`: the real application composition/wiring was exercised across the relevant module boundaries; may use controlled fakes for external providers.
- `BROWSER_SMOKE_PASS`: Agent Browser completed against the deployed staging URL and asserted user-visible results; any VLM visual review is recorded separately with the reviewed screenshots/checkpoints.
- `OWNER_STAGING_PASS`: owner-side infrastructure checks passed on staging.
- `OWNER_PRODUCTION_PASS`: production checks passed with owner-approved evidence.

A docs-only run, skipped job, conditional lane, mock protocol test, local sandbox, or test discovery count is not equivalent to a higher evidence tier.

---

## 2. Baseline facts agents must preserve and revalidate

At the baseline sweep, the repository inventory reported 18 module roots and 10 target domains without a standalone root. The 10 were:

1. Content
2. Localization / Multi-Currency
3. Services Marketplace
4. Marketing
5. Tax / Compliance
6. Support / Dispute
7. Integration Hub
8. Developer / Public API
9. Automation
10. Operations

The module inventory is maintained in `docs/audit/MODULE-28-MASTER-INVENTORY.md`. Re-fetch the current version before starting; do not assume this baseline remained unchanged.

The latest code-carrying CI evidence inspected for `6d45b61` was:

- CI run `52757807661`: Tests 2,383 / 10,496 assertions with 66 environment-gated skips; Security 278 / 881; MysqlConcurrency 66 / 2,727 on MySQL 8.4; Vite build passed.
- Schema Contract Matrix run `52757807721`: success, zero schema paths for that batch.
- Docs Audit Sync run `52758006824`: success.
- The latest later `main` commit `d7c0898` was a documentation evidence addendum, not a new application-code change.

These numbers are historical baseline evidence only. On execution, re-fetch remote `main`, determine the current code-carrying SHA, and run/inspect tests against that exact SHA.

### 2.1 Existing 18 roots to reconcile

The baseline inventory identified these roots:

`Admin`, `Analytics`, `Asset`, `Cart`, `Catalog`, `Checkout`, `Creator`, `Delivery`, `Engagement`, `Finance`, `Identity`, `License`, `Notification`, `Order`, `Payment`, `Promotion`, `Search`, `Settings`.

Do not recreate these modules or replace their architecture without source evidence and an approved design decision. Reconcile their existing contracts and audit findings first.

### 2.2 Critical pre-existing boundaries to keep explicit

The following remain separate from a green CI claim:

- Real PayPal sandbox/live checkout and refund drills.
- Real AWS S3 bucket/IAM/private-object drills and HARN-09 live MinIO runtime matrix where still blocked.
- Real ClamAV daemon clean/EICAR/outage tests.
- Real private streaming through the actual S3 transport.
- Real SMTP deliverability and SPF/DKIM/DMARC/bounce posture.
- Cloudflare CDN CORS/cache/browser-font loading verification.
- Production or staging load, scheduler, backup/restore, and owner sign-off.
- Business decisions including currency default, IDR payment route, guest checkout, commission, payout, refund/revocation, license taxonomy, KYC, coupon policy, and other still-open DEC items.

Never ask an agent to invent any of these decisions or to collect owner production credentials in chat.

---

## 3. Phase 0 — Re-fetch and reconcile the authoritative scope (P0)

### Task 0.1 — establish immutable remote baseline

1. Fetch current `main` HEAD and repository default branch.
2. Fetch `docs/audit/MODULE-28-MASTER-INVENTORY.md`, `docs/audit/MODULE-COMPLETION-MATRIX.md`, `docs/audit/MODULE-FLOW-ACCEPTANCE.csv`, `docs/audit/MODULE-RELEASE-GATES.md`, `docs/audit/MODULE-CREDENTIAL-REGISTER.md`, `docs/audit/OWNER-VERIFICATION-CHECKLIST.md`, `docs/audit/EXTERNAL-INTEGRATION-PLAN.md`, `docs/SDD_LEDGER.md`, `docs/CHECKPOINTS.md`, and `docs/PROGRESS.md` from that same SHA.
3. Record SHA, tree state, fetched document blob SHAs, workflow runs, and exact evidence SHA.
4. Distinguish docs-only commits from code-carrying commits. A docs-only success must never be substituted for new application-test evidence.
5. Confirm whether new module roots have appeared since the baseline. Inspect the recursive tree; do not rely only on keyword search.
6. Preserve all existing historical audit records. Reconcile append-only rather than rewriting history.

**Acceptance:** a new `28-DOMAIN-IMPLEMENTATION-REGISTER.csv` and a summary section in `MODULE-28-MASTER-INVENTORY.md` are generated from current evidence, with one row for every target domain and an explicit denominator of 28.

### Task 0.2 — prove the 18-vs-28 scope truth

Create `docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv` with at least:

`domain_id,domain_name,architecture_source,scope_status,implementation_status,module_root,related_existing_roots,cross_cutting_evidence,owner_decision_ids,dependencies,agent_owner,acceptance_document,evidence_paths,evidence_sha,agent_evidence_status,production_status,architecture_status,business_policy_status,next_action,blocker,notes`.

Rules:

- Exactly 28 unique target-domain rows; duplicate IDs fail the gate.
- `module_root` must be a real directory in the checked-out tree. Never infer a root from a test folder, route, table, config setting, or mention in documentation.
- If behavior is implemented by an existing module or shared kernel, record `CROSS_CUTTING_ONLY` or `PARTIAL` until an architecture review confirms that this is the intended ownership model. Do not silently call it a standalone domain.
- A missing domain must not be reported as complete merely because adjacent modules provide a few shared primitives.
- Each `POST_MVP` or `OUT_OF_SCOPE_APPROVED` disposition must reference the owner decision or signed scope record that authorizes the deferral.
- If the owner decision is absent, status remains `OWNER_DECISION_REQUIRED`; agents may research and propose options but must not select policy.

**Acceptance:** CI validator checks exactly 28 rows, valid status enums, unique IDs, valid paths, explicit decisions for deferrals, and no `COMPLETE` status unsupported by evidence.

---

## 4. Phase 1 — domain-by-domain discovery and gap classification (P0/P1)

Perform a focused discovery for every one of the ten missing domains. Do not jump directly to generating a large module. Each discovery must:

1. Search routes, controllers, services, tables/migrations, events, permissions, views, API endpoints, jobs/commands, config keys, docs, and tests.
2. Identify existing partial behavior in other roots and its actual owner.
3. Identify duplicate concepts that must not be copied (e.g. coupon core in Promotion is not the Marketing/affiliate domain; currency allowlist is not FX/localization; Order dispute event vocabulary is not a Support/Dispute case-management domain).
4. Identify data ownership, aggregate boundaries, commands/queries, events, permissions, integration ports, state machines, audit/retention obligations, and dependency direction.
5. Classify domain into `MVP_REQUIRED`, `POST_MVP`, `OWNER_DECISION_REQUIRED`, or `OUT_OF_SCOPE_APPROVED` with evidence.
6. Produce one discovery report per domain under `docs/audit/DOMAIN-DISCOVERY/`.
7. Add business policy questions to the existing DEC register; do not encode assumptions into code.

### 4.1 Domain-specific discovery checklist

| Domain | Required discovery questions and minimum scope candidates |
|---|---|
| Content | Is there an actual Content/Blog domain? Check articles, landing pages, specimen editorial content, SEO metadata, publishing lifecycle, sanitizer, roles, revisions, scheduling, media references, and public cache invalidation. Catalog descriptions or static views are not a Content module. |
| Localization / Multi-Currency | Separate locale/translation from money primitives. Investigate locale negotiation, message catalogs, fallback, formatting, timezone, currency selection, FX source and immutable rate snapshots, checkout rate-lock, rounding, ledger settlement, and auditability. `SupportedCurrencies` alone is not this domain. Never invent an FX source or conversion policy. |
| Services Marketplace | Determine whether service gigs/briefs/proposals/contracts/milestones/revisions/escrow/deliverables/disputes exist. Define an explicit service-to-Asset delivery boundary and IP/license terms only after owner policy. Digital font product sales are not proof of services marketplace. |
| Marketing | Distinguish campaigns, attribution, UTM, referrals, affiliate tracking, lead capture, consent, fraud, commissions, and refund reversals from Promotion coupon functionality. Do not duplicate coupon redemption into a new marketing aggregate. |
| Tax / Compliance | Discover tax jurisdiction, rate/effective-date snapshots, VAT/PPN, invoice requirements, withholding, KYC/AML-related obligations, data retention, and audit trails. All legal/tax policy must be owner-approved; no guessed legal defaults. |
| Support / Dispute | Determine whether a real case/ticket lifecycle exists beyond order dispute event names and provider webhook statuses. Check case ownership, evidence attachment, communication, SLA, escalation, resolution, refund/chargeback linkage, and audit history. |
| Integration Hub | Discover provider registry, credentials references, webhook subscriptions, signing/rotation, retries, delivery logs, mapping, per-tenant configuration, and admin controls. Existing one-off Payment/S3/SMTP adapters do not automatically amount to a general Integration Hub. |
| Developer / Public API | Discover API key management, scopes, tenant isolation, versioning, rate limits, OAuth/service accounts, idempotency, webhooks, OpenAPI docs, SDK/client support, audit logs, and revocation. No API key column alone proves this domain exists. |
| Automation | Discover event-triggered rules, user-configurable workflows, conditions/actions, schedules, execution state, retries, safety bounds, audit, and idempotency. Existing cron/scheduler commands are not a configurable Automation domain. |
| Operations | Discover operational console, health/readiness, queue/outbox inspection, failed-job replay, safe admin tools, deployment/runtime posture, incident/audit, retention, backup evidence, and role separation. Existing runbooks alone do not prove an Operations domain root. |

### 4.2 Discovery deliverable schema

Each `DOMAIN-DISCOVERY-<DOMAIN>.md` must contain:

- Executive finding and exact audited SHA.
- Evidence searched (paths, migrations, routes, tests, event names, config, permissions).
- Confirmed implementation versus similarly named but insufficient partial behavior.
- Proposed bounded domain responsibilities and explicit non-responsibilities.
- Dependencies and allowed dependency direction.
- Candidate aggregates/entities/value objects/state machines.
- Candidate commands/queries/events and integration contracts.
- Persistence ownership, migration requirements, indexes/unique/FK constraints.
- Authorization, tenant/owner scope, abuse controls, audit and retention.
- Required user-facing/admin workflows and failure states.
- Business decisions needed; exact DEC references or proposed DEC entries.
- MVP/post-MVP recommendation with rationale, owner approval status.
- Test strategy including unit, DB integration, cross-module, security, concurrency and browser smoke where relevant.
- Explicit `DO NOT IMPLEMENT` list for unapproved policies or adjacent-module duplication.

**Acceptance:** all ten reports exist and each report concludes with a scope classification. A report with unresolved business policy cannot mark implementation tasks as unblocked.

---

## 5. Phase 2 — create implementation plans for missing domains (P1, gated by scope decision)

For each domain approved as `MVP_REQUIRED`, create a separate plan and checkpoint sequence. Do not combine unrelated missing domains into one giant PR.

Suggested deliverables:

- `docs/plans/DOMAIN-<NAME>-IMPLEMENTATION-PLAN.md`
- `docs/checkpoints/DOMAIN-<NAME>-CHECKPOINTS.md`
- Architecture decision records only where an actual decision is necessary.
- Migration manifest updates only when the implementation needs schema changes.
- Domain evidence matrix rows and release gates.

Each plan must define:

1. Scope, explicit exclusions, user/actor stories and acceptance criteria.
2. Domain model and state transition table.
3. Application commands and queries.
4. Repository interfaces and concrete DB adapters.
5. Events/outbox contracts and exact consumers.
6. Controller/routes/views or API boundary.
7. Permission matrix and denial behavior.
8. Validation and abuse controls.
9. Migration/PK/FK/unique/index design with forward-only compatibility rules.
10. Unit, feature, integration, contract, mutation, concurrency and browser tests.
11. Operational requirements: scheduler, retries, monitoring, logs, retention, rollback/compensation.
12. Documentation, evidence and CI gates.

### 5.1 Module construction constraints

- Follow the existing CodeIgniter 4 modular-monolith architecture and DDD conventions.
- Respect table ownership. Never create a second owner for an existing table or domain fact.
- Cross-module communication uses existing frozen interfaces/events or an explicitly reviewed new contract. Do not query another module's private tables directly without a documented ADR/contract.
- Maintain idempotency and post-commit outbox semantics for cross-module side effects.
- No silent fallback for money, storage, scanning, payment, licensing, tax, or identity policy.
- Do not add a migration solely to make a weak test pass. Schema changes require a justified domain requirement and the Schema Contract Matrix.
- No fake module root containing only placeholder classes or empty directories to make the count say 28.
- If a domain is intentionally cross-cutting rather than standalone, document the architecture decision and keep the module-root denominator honest.

**Acceptance:** approved MVP domain implementation has real persistence and user/actor workflows; all migrations are represented in the schema inventory and parity checks; CI tests the exact implementation SHA.

---

## 6. Phase 3 — module completion and cross-module wiring audit (P0)

The existing 18 module roots must be evaluated by behavior and real wiring, not file count. Re-fetch current evidence before using the checklist.

### 6.1 Existing-root matrix

At minimum, retain one register row per root:

| Root | Critical cross-module obligations to prove |
|---|---|
| Identity | registration/login/session, verification/reset, privileged MFA policy, auth context, permission boundaries, email/outbox delivery |
| Creator | application/moderation, public store visibility, product ownership, encrypted payout data, payout re-authentication, Finance handoff, KYC decision gate |
| Catalog | draft/edit/review/publish/archive/suspend, Asset attachment, License options, public visibility, Search indexing, cache invalidation, Engagement integration |
| Asset | upload session, validation, scan-before-ready, private masters, immutable versions, S3/ClamAV adapter boundaries, preview generation, cleanup/reconciliation |
| Search | query/filter/sort/pagination, visibility correctness, deterministic ordering, production relevance and performance review |
| Cart | add/update/remove/clear, owner isolation, expiration, live-price revalidation, currency and coupon interactions |
| Checkout | session lifecycle, snapshot immutability, coupon reservation/re-evaluation, payment capability preflight, idempotency/replay and no partial writes |
| Order | placement, immutable order/line/license snapshots, status transitions, expiry, payment/refund/revocation linkage |
| Payment | initiation, gateway capability, webhook signature, duplicate intake, reconciliation, settlement serialization, refund lifecycle, late recovery and operator gates |
| License | entitlement issuance from paid order, per-item snapshot, idempotency, revocation/refund policy gate, buyer library/receipt |
| Delivery | entitlement authorization, grant issue/redeem/expiry, private streaming, range/size/checksum, filename/header security, no master exposure |
| Finance | order settlement, creator/platform ledger accounts, balanced double-entry, refund adjustment, payout, reconciliation, operator audit and owner policy |
| Notification | template mapping, enqueue/outbox, claim/backoff/lease, retries, dead state, email wiring, real SMTP deliverability owner gate |
| Analytics | event capture from production wiring, privacy/actor extraction, dashboard/funnel, retention, query plans and event-contract completeness |
| Promotion | coupon evaluation, claim/reservation, concurrent redemption, order snapshot, live policy approval; distinguish from Marketing |
| Admin | RBAC, audit trail, dashboard, moderation, operational visibility, stable pagination and denial behavior |
| Settings | typed catalog, validation, service-owned atomic update, persistence, safe omission semantics, operating mode decisions |
| Engagement | verified-purchase reviews, moderation/reporting, wishlist, product detail integration, visibility and IDOR security |

### 6.2 Production wiring proof is mandatory

For every cross-module event subscription or registry wiring:

1. Identify the production registration path, not a hand-built test dispatcher only.
2. Start from a cold registry/container to avoid test order dependence.
3. Insert or produce the real outbox row through the upstream path wherever possible.
4. Execute the real OutboxProcessor/event dispatcher.
5. Assert exactly the intended persisted downstream effects, audit records, and idempotency.
6. Perform a mutation acceptance test: temporarily remove or disable the production subscription in a controlled test mutation and prove the wiring lane fails. Restore source and verify clean tree.
7. Record the exact source path, test path, command, SHA and CI run.

Do not use only direct command invocation or manually constructed test subscribers as evidence that production service registration is wired.

---

## 7. Phase 4 — Commerce Golden Path E2E (P0)

Create a focused suite with real app composition and a real isolated test database. Fakes are allowed only at external provider boundaries; internal module repositories and event wiring must use their production implementations.

### 7.1 Required test suite and file layout

Recommended suite name: `CommerceE2E`.

Recommended files:

- `tests/commerce-e2e/CommerceGoldenPathTest.php`
- `tests/commerce-e2e/CommerceFailureRecoveryTest.php`
- `tests/commerce-e2e/CommerceRefundAndRevocationTest.php`
- `tests/commerce-e2e/CommerceTestEnvironment.php`
- `tests/_support/CommerceE2E/` for reusable fixtures, external boundary fakes, and assertions.

Add a named `CommerceE2E` suite to `phpunit.xml` and a separate CI job or clearly named CI step. It must run after migrations on the intended database engine. Keep it distinct from the broad unit/feature suite so a release report can show this journey explicitly.

### 7.2 Happy-path journey — required sequence

**Actor setup**

- Create buyer, creator and moderator/admin using the real auth/role persistence path.
- Grant only the permissions required for the scenario.
- Stage a creator with an approved store profile.

**Catalog publication**

1. Creator creates a product draft with a real test font fixture or approved minimal valid fixture.
2. Creator uploads through the real application service composition and local filesystem adapter.
3. Validation and scan boundary execute; use a deterministic clean scanner fake for agent-side E2E, but assert the scan record is persisted and ready transition is impossible without it.
4. Product is submitted for moderation.
5. Moderator approves and publishes the product through the HTTP/controller or production command path.
6. Assert catalog visibility, public product detail and Search discoverability.

**Cart and checkout**

7. Buyer opens public product detail and adds it to cart.
8. Assert cart ownership and current product/version/license option.
9. Initiate checkout from the cart through its production service/controller.
10. Apply a valid coupon only when the fixture policy is explicitly approved for the test scenario; test both no-coupon baseline and coupon branch.
11. Change the live price or product availability between session initiation and confirmation in a negative test; assert deterministic repricing/refusal and no duplicate order.
12. Confirm checkout through HTTP with the fake gateway boundary and assert one order, immutable item/price/currency/license snapshot, one payment attempt and stable idempotency.

**Payment and settlement**

13. Initiate fake provider payment through the actual registered adapter boundary.
14. Deliver a correctly signed fake webhook through the real HTTP webhook route; do not call the payment command directly.
15. Assert webhook intake row, dedupe behavior, payment attempt state, order paid transition and emitted `order.paid` outbox event.
16. Run the actual OutboxProcessor using the production module registry.
17. Assert Finance production subscription creates exactly one balanced ledger settlement, expected creator/platform entries, and audit record.
18. Assert License production subscription creates one entitlement per eligible order item, using frozen license and asset-version snapshot facts.
19. Assert Notification and Analytics subscribers process relevant events when registered; assert one expected outbox/analytics fact per event, without making external SMTP delivery a prerequisite for agent-side E2E.

**Library and download**

20. Buyer opens the account library and sees only the buyer's entitled item.
21. Buyer requests a download grant through Delivery's real HTTP/controller boundary.
22. Redeem grant and download through the real local storage/streaming adapter and HTTP response path.
23. Assert bytes, size, SHA-256, content disposition, safe filename, no public master URL, no leaked private object key, no presigned URL stored in DB/log.
24. Assert another buyer cannot view entitlement, issue/redeem grant, or access the stream (404/403 semantics as specified).

**Final consistency checks**

25. Assert exactly one order, one paid attempt/captured fake transaction, one settlement, one entitlement per eligible line, one authorized grant redemption, one download audit event, no duplicate side effects, no orphan outbox rows, and no unexpected private/public object.
26. Assert all business invariants after the complete journey, not only response codes.

### 7.3 Required negative and recovery journeys

At minimum:

- Unsupported provider/currency route rejected before order placement.
- Unknown provider fail-closed.
- Repeated checkout confirm idempotent; no second order/attempt.
- Duplicate webhook delivery does not double settle or issue duplicate entitlements.
- Webhook and reconciliation race produces one settlement.
- Crash/retry between order placement and checkout session confirmation preserves the original order snapshot.
- Scanner unavailable/infected leaves upload quarantined; never `ready`.
- Storage transport failure cleans up or leaves a durable retry/reconciliation intent.
- Payment failure leaves order safely unpaid and retryable; no silent provider fallback.
- Refund command/event produces one refund adjustment; cumulative partial refunds reconcile exactly; duplicate refund event is idempotent.
- Refund policy must not be invented. Where DEC-012/DEC-013 or other rules remain open, test fail-closed mechanics and mark user-policy branch blocked.
- Entitlement revoke/hold is exercised only under an approved policy scenario; no code may infer revocation semantics.
- Download expired/replayed/foreign grant denied.
- Outbox retry, lease expiration, dead state and replay do not double-book finance or deliver duplicate business facts beyond the documented at-least-once semantics.

### 7.4 Commerce E2E quality gates

- Test must fail if any required production registration is removed (mutation acceptance for key event subscriptions).
- Test must run on exact code SHA after schema migrations.
- Test must use the real DB repositories and application service composition, not all in-memory doubles.
- Test must not require production credentials.
- Test external provider boundaries with deterministic fake adapters, clearly reported as fake-boundary evidence.
- All test data is isolated and cleaned safely; no production or developer database mutation.
- Test is deterministic; no sleeps as synchronization; use fixed clocks/barriers where appropriate.
- Capture test logs and a machine-readable evidence summary artifact.

**Definition of done:** one successful complete happy-path run plus the required negative/recovery test set, with persisted DB/object/audit/outbox assertions and mutation acceptance for critical wiring.

---

## 8. Phase 5 — Agent Browser + selective VLM and deployed staging smoke (P1)

Do not introduce a heavyweight browser-test framework solely to automate browser journeys. Use **Vercel `agent-browser` as the browser-control layer** and the available agent runtime's **Vision-Language Model (VLM)** only for visual reasoning/checkpoints that cannot be established reliably from the accessibility snapshot or deterministic assertions.

The two responsibilities are deliberately separate:

- **Agent Browser** opens and controls a real browser, reads compact accessibility snapshots, interacts with elements, and captures screenshots. Its CLI uses named sessions and element refs; refs must be refreshed after navigation or DOM changes.
- **VLM** evaluates selected screenshots against explicit visual acceptance criteria. It does not replace server-side assertions, database assertions, authorization checks, or deterministic business tests.

Official implementation reference: `https://github.com/vercel-labs/agent-browser` (Apache-2.0). Pin the CLI version and keep its installation reproducible. Do not assume the CLI itself supplies a VLM model; VLM invocation belongs to the approved agent runtime/model adapter.

### 8.1 Architecture and test layers

Keep browser verification split into three inexpensive layers:

1. **Deterministic application tests (required):** PHPUnit feature/integration/MySQL tests remain the source of truth for business rules, persistence, permissions, idempotency, payment/order/ledger/license/download correctness, and event wiring. They must not depend on a VLM judgement.
2. **Agent Browser interaction smoke (P1):** a small set of real-browser journeys driven through accessibility snapshots, semantic locators and element refs. Use exact text/value/state assertions wherever possible. Normal navigation and form interaction must not require a VLM call.
3. **VLM visual checkpoints (selective):** inspect a screenshot only when the acceptance criterion is visual (layout, responsive overflow, clipped content, missing elements, broken visual hierarchy, modal/overlay state, font rendering, or a custom canvas/control that is not adequately represented by accessibility data).

A VLM pass cannot upgrade a failed deterministic assertion. A deterministic pass cannot be called a visual pass if the required visual checkpoint was not run. Report the two outcomes separately.

### 8.2 Agent Browser implementation

Recommended paths:

- `tests/browser-agent/scenarios/` — concise journey definitions and expected outcomes.
- `scripts/browser-agent/` — deterministic command orchestration and result normalization.
- `.github/workflows/browser-agent-smoke.yml` — local/CI browser smoke.
- `.github/workflows/staging-agent-browser-smoke.yml` — owner-triggered protected staging smoke.
- `artifacts/browser-agent/` — ephemeral output directory; publish only sanitized evidence.

Pin `agent-browser` to an exact approved version in the project lockfile. Install the browser in the CI job with the documented installation command and cache only version-matched browser binaries. Do not use floating `npx` downloads in release-critical runs.

Illustrative CLI flow (the implementation must use the exact pinned version's supported flags):

```bash
npx agent-browser --session fontmarket-smoke open "$BASE_URL"
npx agent-browser --session fontmarket-smoke wait --load domcontentloaded
npx agent-browser --session fontmarket-smoke get title
npx agent-browser --session fontmarket-smoke snapshot -i
# Interact using refs from the latest snapshot or accessible semantic locators.
# After navigation or a DOM-changing action, take a fresh snapshot.
npx agent-browser --session fontmarket-smoke screenshot artifacts/browser-agent/home.png
npx agent-browser --session fontmarket-smoke close
```

Implementation rules:

- Use a named isolated session per environment/run; never reuse an authenticated session across unrelated roles or test runs.
- Prefer `snapshot -i`, accessible roles/names, labels and refs for discovery and interaction. Do not dump the complete DOM or page source into the agent context.
- Re-snapshot after navigation or any DOM-changing interaction; never reuse stale refs.
- Batch independent CLI calls in one shell invocation where safe. Keep the browser session alive between commands rather than relaunching a browser for each step.
- Use explicit waits for observable state or load conditions; do not add arbitrary sleeps. Prefer a condition such as expected text/URL/element or `domcontentloaded`; use `networkidle` only on routes known to become quiet because polling, SSE or WebSockets can prevent it from resolving.
- Assert URLs, visible text, element state, form values and expected app feedback deterministically. A successful click alone is not evidence that the action succeeded.
- Close sessions and clean test data in a `finally`/always-run cleanup path.
- Restrict the session to the intended test account and test environment. Do not expose admin credentials or enable destructive production actions.

### 8.3 Minimum browser journeys

Keep the default suite intentionally small and high-value:

1. **Guest storefront:** homepage, catalog listing, one filter/sort action, collections and product detail.
2. **Buyer:** seeded test login, cart, checkout using a fake/sandbox provider, order result, library and authorized download.
3. **Creator:** seeded test login, dashboard, open product draft/editor and verify one safe upload/preview path using test assets.
4. **Access control:** guest cannot open protected pages; buyer cannot access another buyer's order/library/download; non-admin cannot open admin-only areas.
5. **Responsive smoke:** agreed desktop and mobile viewport at a small number of critical pages (homepage, product detail, checkout/account page).

Do not duplicate the full business scenario matrix in browser automation. The complete negative, refund, retry, concurrency, settlement and idempotency coverage belongs in deterministic backend/integration tests. Browser journeys validate that the real UI is usable and correctly connected to those proven application flows.

### 8.4 VLM visual checkpoint policy — cost-controlled

VLM is **not** the default control loop for every browser step. It is a selective visual reviewer:

- Run VLM only for a named visual acceptance criterion or when accessibility information is insufficient (for example custom canvas, visually ambiguous state, responsive layout, font/asset rendering, clipping/overlap, or modal stacking).
- Prefer one VLM review per meaningful page state/checkpoint, not one review per click. Capture a screenshot after the journey reaches the relevant stable state.
- Batch a small set of related screenshots from the same journey into one review request when supported by the selected VLM runtime. Do not resend unchanged screenshots after a successful review.
- Resize/compress screenshots to the smallest resolution that still preserves the relevant UI details. Capture only the viewport/region under test; avoid full-page screenshots unless the criterion requires full-page layout.
- Use an explicit checklist/prompt with expected state, target viewport, critical visible elements and forbidden visual regressions. Ask for structured findings: `PASS`, `FAIL`, or `INCONCLUSIVE`, severity, evidence region, concise reason, and confidence.
- VLM must not infer hidden backend state, financial correctness, authorization correctness, or successful file delivery from appearance alone. Verify those via application/API/database evidence.
- If the VLM adapter/runtime is unavailable or its cost budget is exceeded, run the Agent Browser deterministic smoke where possible and report `VLM_VISUAL_REVIEW=NOT_RUN` or `BLOCKED`; do not silently mark visual acceptance as passed.
- Never send secrets, session cookies, personal/customer data, private asset masters, payment details or production-only screens to a VLM service. Use seeded fictional data and sanitized screenshots.

Keep a separate machine-readable visual review result, for example:

```json
{
  "review_type": "VLM_VISUAL_CHECKPOINT",
  "environment": "local|ci|preview|staging",
  "commit_sha": "<exact-sha>",
  "scenario": "buyer-checkout-review",
  "viewport": "desktop-1440x900",
  "result": "PASS|FAIL|INCONCLUSIVE|NOT_RUN",
  "criteria": ["primary action visible", "no horizontal overflow", "order summary readable"],
  "findings": [],
  "screenshot_artifact": "<sanitized-relative-path>",
  "model_id": "<approved-model-id-or-runtime-label>"
}
```

Do not record hidden reasoning or full model transcripts. Retain only the structured result and necessary sanitized visual evidence.

### 8.5 Staging smoke workflow

Create `.github/workflows/staging-agent-browser-smoke.yml` with explicit triggers:

- `workflow_dispatch` for owner-triggered runs.
- Optional trusted deploy-completion trigger only after a real deploy workflow exists.
- Never run against an untrusted PR URL or production by default.

Inputs/configuration:

- `BASE_URL` from a protected GitHub Environment variable or trusted deployment output.
- Test-only user identities and credentials from protected GitHub Environment secrets. Never ask the user to paste production credentials into chat or Markdown.
- Fake/sandbox payment provider only; no live charges, refunds or payout actions.
- Explicit environment label: `local`, `ci`, `preview`, `staging`, or `production`.
- VLM review enabled only when an approved model runtime is configured, the visual checkpoint is required, and the budget guard permits it. No secrets or model credentials in repository files.

Assertions:

- Health/readiness endpoint returns expected status and build identity.
- Homepage, catalog, collections and product detail render and expose expected content.
- Buyer/creator/admin test-role access is constrained as intended.
- Buyer cart-to-checkout-to-fake/sandbox payment-to-library flow renders the expected persisted order outcome.
- Asset preview/font resource loads with expected content type and browser-visible behavior; CORS/cache behavior may also require network/HTTP assertions.
- Download authorization and content integrity for a seeded test asset are checked outside visual inference.
- No fatal page errors or unhandled application errors occur during the run.
- Required VLM checkpoints are explicitly reported as pass/fail/inconclusive/not-run.

Artifacts:

- Compact JSON summary: commit SHA, deployment id, environment, base URL host only, scenario, start/end, deterministic pass/fail/skipped and VLM result.
- Sanitized screenshots only for named visual checkpoints or failures; no default full video/trace capture.
- Redacted command output and concise logs; do not upload cookies, storage state, credentials, private URLs, full page source or raw model transcripts.
- Keep artifact retention short and bounded.

A workflow pass against localhost is not a staging pass. A preview deployment is not production. Record the exact environment tier and release SHA.

---

## 9. Phase 6 — Demo and live-site readiness (P1/P0 before launch)

### 9.1 Define what “demo” means

Maintain distinct targets:

- `LOCAL_DEMO`: local `php spark serve`; useful for agent UI checks only.
- `PREVIEW_DEMO`: temporary hosted preview for a branch/PR; not production.
- `PUBLIC_DEMO`: stable public showcase with seeded fictional/demo data and fake/sandbox payment only.
- `STAGING`: production-like private environment with controlled test users, real-like infrastructure and sandbox integrations.
- `PRODUCTION`: actual customer-facing site with owner-approved policies and real integrations.

Never call a local rehearsal a live site. Never expose admin credentials, real customer data, private masters, payment secrets or internal operational endpoints in a public demo.

### 9.2 Deployment workflow discovery and implementation

First discover whether any deploy platform/pipeline exists outside the currently visible repository workflows. If none is configured, write a deployment architecture decision and runbook before creating a deploy workflow. Do not guess hosting provider or production URL.

The repository currently has a deployment runbook, but the inspected CI workflow does not deploy the app. `app/Config/App.php` default base URL is localhost, and `composer.json` homepage remains a placeholder. These are not inherently runtime bugs, but they are insufficient evidence of a deployed demo/live site.

Create or update:

- `docs/runbooks/DEPLOYMENT.md`
- `docs/runbooks/STAGING-ENVIRONMENT.md`
- `docs/runbooks/DEMO-ENVIRONMENT.md`
- `docs/runbooks/PRODUCTION-RELEASE.md`
- `.github/workflows/deploy-preview.yml` (only if preview deploy provider approved)
- `.github/workflows/deploy-staging.yml` (only when target platform and credentials ownership approved)
- `.github/workflows/staging-browser-smoke.yml`

Deployment workflow must use protected environment approvals for staging/production, immutable commit SHA, locked dependencies, migrations pre/post gates, asset build, health check, smoke test, rollback strategy, deployment metadata and release evidence. It must never echo secrets or expose deployment tokens.

### 9.3 Public demo safety

Public demo must use:

- Fictional seeded users/creators/products, visibly labeled demo content.
- No real payout/bank information.
- Fake payment adapter or explicitly isolated provider sandbox only.
- No live payment/capture/refund capability.
- Private storage for masters; demo previews only use approved preview derivatives.
- Download caps and disposable test entitlements.
- Resettable database/seed state or scheduled data refresh with audit.
- Rate limiting, abuse controls and cost limits.
- No admin account shared publicly; separate operator access behind protected auth.

### 9.4 Live-site verification checklist

A live-site may be labeled `VERIFIED` only when all applicable items have evidence:

- [ ] Exact production URL is recorded in protected release metadata and owner-approved docs.
- [ ] DNS, TLS certificate, HTTPS redirect, HSTS and trusted proxy configuration verified.
- [ ] `app.baseURL` and canonical/SEO URLs resolve to the actual domain.
- [ ] Production environment boots with no unsafe posture acknowledgments silently left on.
- [ ] MySQL production schema passes inventory/pre/post and no-pending migration gates.
- [ ] Object storage uses private S3 bucket, least privilege, public access block, versioning/lifecycle as decided.
- [ ] Real ClamAV is selected and clean/EICAR/outage drills are owner-verified.
- [ ] Real payment provider sandbox/live route and webhook authenticity have the correct environment-tier evidence.
- [ ] Real SMTP, verified sender, SPF/DKIM/DMARC and bounce/delivery tests are owner-verified.
- [ ] CDN preview CORS/cache behavior and browser font delivery verified.
- [ ] Scheduler/outbox/asset/reconciliation jobs observed executing.
- [ ] Backup/restore rehearsal and retention policy evidenced.
- [ ] Monitoring/alerting/log retention/incident runbook owners identified.
- [ ] Browser smoke passes on the deployed environment at the exact release SHA.
- [ ] Business decisions and legal/tax/payout policies relevant to enabled features are ratified.
- [ ] Owner signs the release checklist and evidence packet.

A green CI build alone cannot satisfy this checklist.

---

## 10. Phase 7 — evidence and dashboard integrity (P0)

### 10.1 Update evidence sources from the exact SHA

Reconcile:

- `docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv` (new 28-row denominator)
- `docs/audit/MODULE-28-MASTER-INVENTORY.md`
- `docs/audit/MODULE-COMPLETION-MATRIX.md`
- `docs/audit/MODULE-FLOW-ACCEPTANCE.csv`
- `docs/audit/MODULE-RELEASE-GATES.md`
- `docs/audit/MODULE-CREDENTIAL-REGISTER.md`
- `docs/audit/OWNER-VERIFICATION-CHECKLIST.md`
- `docs/audit/EXTERNAL-INTEGRATION-PLAN.md`
- `docs/SDD_LEDGER.md`
- `docs/CHECKPOINTS.md`
- `docs/PROGRESS.md`
- `README.md` (only status summary/evidence pointers; don't turn README into a second source of truth)

Every flow matrix row must identify:

`flow_id,module/domain,actor,precondition,action,expected_result,negative_path,test_path,test_type,adapter_mode,evidence_tier,code_sha,ci_run,job_name,artifact_or_log,responsibility,owner_blocker,next_action`.

`test_type` must distinguish `unit`, `feature_http`, `integration`, `mysql_concurrency`, `contract`, `mutation`, `browser`, `staging_smoke`, `production_smoke`.

`adapter_mode` must distinguish `real_local`, `real_mysql`, `fake_provider`, `mock_protocol`, `local_storage`, `real_s3`, `noop_scanner`, `real_clamav`, `sandbox_provider`, `live_provider`.

### 10.2 No stale evidence propagation

- A row is `CI_PASS` only when the exact source workflow for the code SHA actually ran and passed.
- A skipped job is `SKIPPED`, never `PASS`.
- Docs-only CI no-op is not new test evidence.
- If a test path was renamed/deleted, update the matrix and verify the replacement path.
- Test count growth is not proof of flow coverage.
- Add a validator that checks all referenced test paths exist and all CI run IDs match the documented SHA/job/workflow.
- Keep historical CI evidence but label it historical.
- A later successful run cannot retroactively prove a previously skipped external provider integration.

### 10.3 Reports required

Produce:

1. `docs/audit/28-DOMAIN-STATUS-REPORT.md`
2. `docs/audit/COMMERCE-E2E-EVIDENCE-REPORT.md`
3. `docs/audit/BROWSER-STAGING-SMOKE-REPORT.md`
4. `docs/audit/DEMO-LIVE-SITE-READINESS-REPORT.md`
5. `docs/audit/OWNER-PENDING-VERIFICATION-REGISTER.csv`

Each report includes summary, exact SHA, executed commands, run/job IDs, evidence links, failures, skipped tests, limits, owner blockers, and final disposition.

---

## 11. Proposed execution order and dependency gates

| Order | Work item | Priority | Can proceed without owner secret? | Gate |
|---:|---|---|---|---|
| 1 | Re-fetch baseline and create 28-domain register | P0 | Yes | Exactly 28 rows and truthful 18-root inventory |
| 2 | Ten missing-domain discovery reports | P0 | Yes | Every domain classified; no invented policy |
| 3 | Reconcile 18-root module matrix and stale flow evidence | P0 | Yes | All current paths and exact SHA evidence verified |
| 4 | Add CommerceE2E suite with fake external boundaries | P0 | Yes | One end-to-end buyer-to-download path + failure/recovery lanes |
| 5 | Mutation-check all critical production event subscriptions | P0 | Yes | Missing registration causes test failure |
| 6 | Agent Browser interaction smoke on isolated local/CI app; selective VLM checkpoints | P1 | Yes for interaction smoke; VLM depends on approved runtime | Real-browser journey passes; deterministic and visual outcomes reported separately |
| 7 | Provision/reconcile preview or demo target | P1 | Platform approval needed | Safe public demo, no live charge/private master leakage |
| 8 | Deploy staging and run Agent Browser staging smoke + required selective VLM checks | P1 | Protected staging test secrets; VLM runtime only if enabled | Exact deployment SHA and smoke evidence |
| 9 | Build missing MVP-required domains | P1 | Depends on accepted scope/DEC approvals | Each domain separate plan, migration and tests |
| 10 | Owner real integrations and production release | P0 before live launch | Owner-managed credentials and infrastructure | Owner proof + release sign-off |

Do not start implementation of missing domains before Tasks 1–3, except narrowly scoped discovery work. Do not deploy to a guessed target.

---

## 12. CI workflow changes

### 12.1 Required workflows / suites

- Existing `CI`: preserve current migration, Tests, Security, MysqlConcurrency and Vite build gates.
- New `CommerceE2E`: run on code-changing pushes/PRs, after schema migration; explicit job name and artifact.
- New `BrowserAgentSmoke`: run the pinned Agent Browser CLI against an isolated local application with seeded test data; compact JSON evidence and sanitized screenshots. VLM is optional/selective and not required on every PR.
- New `StagingAgentBrowserSmoke`: manual or trusted deploy-completion trigger, protected environment and explicit target URL; VLM visual review only at defined checkpoints and within a configured budget.
- Existing `Docs Audit Sync`: extend registry only if necessary to collect the new suites; it must remain a read-only evidence collector, not rerun expensive engineering suites.
- New scope/evidence validator: validate the 28-domain register and flow matrix cheaply on docs/code changes.

### 12.2 Cost and reliability constraints

- Do not make documentation-only edits rerun heavyweight DB or browser suites when change detection safely proves docs-only.
- A required new code path must trigger the correct source suite. Never optimize cost by skipping tests for code changes.
- Pin Agent Browser and cache only version-matched browser binaries; keep screenshots and other artifacts bounded and sanitized. Avoid default video/trace capture.
- Set explicit timeouts, worker limits, deterministic seed/reset, and concurrency groups.
- A skipped job must be visible in the report and cannot silently satisfy a required release gate.

---

## 13. Security, credentials, and environment policy

- Never ask the user to paste AWS, PayPal, SMTP, Cloudflare, database production credentials into chat or Markdown files.
- Agents use ephemeral test secrets, local mock/fake services, and CI service containers.
- Owner secrets belong only in protected GitHub Environments or the approved deployment secret manager.
- No credentials in commits, PR comments, Actions output, test snapshots, browser session exports, screenshots, VLM inputs, or generated reports.
- Production integration tests must be opt-in, explicitly approved, and use low-risk owner-managed test resources; no live capture/refund or destructive object operation without a documented owner drill.
- Do not run load test against production without explicit approval and a bounded profile.
- Never deploy, migrate, seed, delete data, modify DNS or change production resources without explicit owner authorization.

---

## 14. No-go actions

Agents must not:

- Claim 28 domains complete because 18 roots were audited.
- Create empty placeholder module roots to inflate inventory counts.
- Treat Content views as a Content domain, SupportedCurrencies as Localization/FX, coupon as Marketing, order dispute statuses as Support, cron jobs as Automation, runbooks as Operations, or one-off adapters as Integration Hub without an approved architecture decision.
- Rewrite frozen module contracts, ADRs, business decisions, migrations or schema ownership without a separately reviewed change.
- Replace real application composition with fakes inside the CommerceE2E path.
- Claim browser E2E from PHPUnit feature tests.
- Claim live-site from `php spark serve`, Vite build, or HTTP checks against localhost.
- Treat mock PayPal/S3/ClamAV/SMTP tests as real integration verification.
- Mark owner-side gates closed without real owner evidence.
- Commit, push, merge, deploy, or mutate remote infrastructure unless explicitly authorized by the user.

---

## 15. Global acceptance criteria

This work order is complete only when all applicable criteria below are satisfied and evidence is committed:

### 28-domain scope

- [ ] Current architecture source of truth is identified and versioned.
- [ ] Register contains exactly 28 unique domain rows.
- [ ] Current standalone root count is verified from the Git tree.
- [ ] Each no-root domain has a discovery report and explicit scope classification.
- [ ] Each intentionally deferred/out-of-scope domain has an owner-approved decision.
- [ ] No partial/cross-cutting implementation is misreported as a complete standalone domain.
- [ ] All MVP-required no-root domains have separately approved implementation plans; implementations are either delivered and tested or explicitly blocked by owner decision.

### Existing modules

- [ ] All 18 existing roots (or updated count, if proven by current tree) have current evidence rows.
- [ ] Every critical production event subscription has a real registration/wiring test.
- [ ] Mutation acceptance proves removal of critical wiring is caught.
- [ ] Cross-module contract and schema ownership are consistent.
- [ ] All open per-module findings are either remediated with tests or explicitly registered as owner/policy/production gaps.

### Commerce journey

- [ ] CommerceE2E happy path completes from catalog publication to buyer download.
- [ ] Order, payment attempt, ledger settlement, entitlement, grant and download are persisted and cross-checked.
- [ ] Required failure/retry/idempotency/concurrency paths pass.
- [ ] Test runs on the intended MySQL engine in CI and emits evidence artifacts.
- [ ] No production credentials are required by agent-side run.

### Browser and site

- [ ] Agent Browser interaction smoke passes in a real browser against the isolated CI application.
- [ ] Required VLM visual checkpoints have separate structured pass/fail/inconclusive/not-run evidence.
- [ ] Staging Agent Browser Smoke passes against a deployed staging URL and exact release SHA.
- [ ] Demo and production URLs/environments are separately classified.
- [ ] Public demo safety controls are verified.
- [ ] Production live-site checklist has owner evidence and sign-off before the site is labelled verified/live-ready.

### Evidence truth

- [ ] All reports and matrices refer to exact SHA, run, job and artifacts.
- [ ] Skips, fakes, mocks, unavailable providers and owner-pending items remain visible.
- [ ] README summary matches authoritative audit documents.
- [ ] Docs Audit Sync or equivalent validator detects stale/missing evidence.

---

## 16. Required final handoff to the owner

At the end of the execution, provide a concise decision report containing:

1. Current remote HEAD and code-carrying SHA.
2. Actual standalone module-root count and 28-domain status distribution.
3. Names of all missing roots, their scope disposition, owner decisions needed, and implementation plans.
4. Existing-root audit status and any remaining agent-side findings.
5. CommerceE2E journey coverage, exact test command, CI run, MySQL evidence and mutation proof.
6. Agent Browser local/CI and staging smoke status, with environment labels; separate VLM visual-checkpoint status and any budget/runtime limitation.
7. Demo/live-site URL status: not configured, preview only, public demo, staging verified, or production verified.
8. All open owner-side gates and why they cannot be agent-closed.
9. Explicit statement of what was not tested or skipped.
10. Confirmation that no production credentials were requested or committed and no unapproved deployment/production mutation occurred.

**Final reporting rule:** use separate counts for `domain scope`, `standalone roots`, `module tests`, `cross-module integration`, `browser smoke`, and `owner production verification`. Never combine them into one misleading completion percentage.

---

## 17. Immediate next actions

Start with the following sequence on the current remote `main`:

1. Re-fetch the source-of-truth architecture document and current `MODULE-28-MASTER-INVENTORY.md`.
2. Build the exact 28-row register from the architecture source and recursive Git tree.
3. Reconcile all ten no-root domains and create the ten discovery reports.
4. Reconcile the 18-root module/flow evidence matrix at the same SHA.
5. Design and implement the CommerceE2E golden path before expanding module scope.
6. Add the pinned Agent Browser CI smoke and a separate protected staging smoke workflow; enable VLM only for named visual checkpoints.
7. Only then implement the approved missing MVP domains and prepare demo/staging deployment work.

Do not ask the owner to repeat information already present in the repository. Where a business choice is genuinely unresolved, preserve it as a decision gate and continue all credentialless engineering work around it.
