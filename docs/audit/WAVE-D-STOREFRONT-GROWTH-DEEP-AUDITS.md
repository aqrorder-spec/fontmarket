# AUDIT Wave D — P1/P2 Storefront & Growth: Domain Discovery + the Deeper-Audit Coverage Snapshots

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main` · **Audited HEAD:** `e58ad96` (code tree identical to `e39cff6`, proven by diff)
**Mandate:** §13.10 Wave D; plan [docs/plans/2026-12-28-audit-waves-c-d-loop.md](../plans/2026-12-28-audit-waves-c-d-loop.md). Evidence floor: CI 52302164658 @ `e39cff6`.
**Method:** read-only §13.5 sweeps + first-hand coverage snapshots for the two deeper-audit lanes. **Honesty boundary:** the "deeper … event and page-level audits" and the "full negative-path and concurrency matrix" are per-module work items (master inventory §Method) — this wave delivers the first-hand coverage snapshot + the named gaps as the tracking baseline, NOT a claim that every branch is audited.

## 0. Discovery sweep record (first-hand at `e58ad96`)

| Pattern (i = case-insensitive) | Scope | Genuine code hits | False positives resolved |
|---|---|---|---|
| `blog\|article\|editorial\|landing page` | modules/, app/Views, app/Controllers | **ZERO genuine** | every `article` hit = the HTML `<article>` element in storefront/creator views; `editorial` = the search-filter input placeholder example |
| `workflow_rule\|rule_engine\|automation` | modules/, app/ | **ZERO** | — |
| domain event classes | modules/*/Domain/Events | **33 classes across 11 modules** (§2 below) | — |

## 1. Content / Blog (SSOT #5)

```text
Module: Content / Blog
Target responsibility: article/type-specimen showcase/landing pages, slug uniqueness, HTML sanitizer,
  scheduled publishing, SEO metadata, cache invalidation, routes, persistence, security tests (CNT-001/002).
Repository root / cross-cutting path: NO MODULE ROOT. Zero cross-cutting primitives (the only slugs/
  sanitization/cache surfaces serve Catalog/Engagement semantics, not editorial content).
Routes and controllers: none editorial (the storefront catalog/collection/review pages are the Catalog +
  Engagement surfaces).
Application commands / queries: none.
Domain entities / policies / invariants: none.
Repositories / adapters: none.
Migrations / tables / FK / unique / indexes: no article/editorial/landing/scheduled-publishing table.
Tests: none.
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6.
Agent-side findings: (a) the content-level sweep resolves EVERY apparent hit to HTML markup (`<article>`
  elements) or a placeholder string ("e.g. editorial" in the search filter input) — the Wave A "storefront
  catalog views only" phrasing is now precisely grounded: zero editorial surface; (b) the generic SEO/
  sanitization primitives an editorial domain would want do not pre-exist anywhere.
Owner-side decisions: editorial roles, content lifecycle, publication/review policy, SEO ownership,
  takedown/retention rules, allowed embed/media policy.
Production-only gaps: all of it.
Risk / severity: P1/P2 (growth/editorial).
Next remediation checkpoint: a Content domain plan behind the owner policy set (CNT-001/002).
Acceptance criteria: the master inventory §2 row 5 agent-side items.
Final status: NO MODULE ROOT FOUND — CONFIRMED.
```

## 2. Automation (SSOT #24) — and the event substrate a rule engine would ride

```text
Module: Automation (default workflow catalog + declarative custom-rule engine)
Target responsibility: immutable default website workflows + a declarative custom-rule engine (JSON AST
  only — no eval/arbitrary PHP/raw SQL), trigger/action allowlists, idempotency (workflow_id,event_id),
  safe override/disable, cooldown, SSRF guards.
Repository root / cross-cutting path: NO MODULE ROOT.
Routes and controllers: none. Application commands / queries: none.
Domain entities / policies / invariants: none.
Repositories / adapters: none.
Migrations / tables / FK / unique / indexes: no workflow/rule table.
Tests: none.
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6.
Agent-side findings — the TRIGGER SUBSTRATE EXISTS, the ENGINE DOES NOT:
  (a) workflow_rule|rule_engine|automation sweep = ZERO;
  (b) the event substrate a default-workflow catalog would subscribe to is real and substantial: 33 domain
      event classes across 11 modules — Asset 2 (uploaded, validation-passed), Catalog 4 (submitted-for-review,
      approved, published, rejected), Checkout 2 (started, confirmed), Creator 2 (application-submitted,
      approved), Delivery 2 (download-requested, download-completed), Finance 2 (payout-requested,
      payout-completed), Identity 1 (user-registered), License 2 (entitlement-granted, entitlement-status-
      changed), Order 10 (created, paid, fulfilled, completed, cancelled, expired, disputed, refunded,
      partially-refunded, payment-failed), Payment 5 (initiated, succeeded, failed, refund-approved,
      refund-processed), Search 1 (search-performed);
  (c) the DELIVERY side for automated messaging exists independently: the transactional outbox
      (outbox_events + notification_attempts + outbox:process every minute) + the Notification template
      system — a default workflow catalog would compose these, never duplicate them;
  (d) the Analytics wildcard-subscription DomainEventRecorder proves the generic event-listening pattern
      is safe in this codebase (record-failure never breaks the emitter).
Owner-side decisions: default workflow catalog, message cadence/quiet hours, permitted actions, rule
  publish authority, override governance, consent requirements.
Production-only gaps: all of it.
Risk / severity: P1/P2; the guardrails are already load-bearing (no eval/no raw SQL — the JSON-AST-only
  constraint is the master inventory's verbatim guardrail).
Next remediation checkpoint: an Automation domain plan behind the owner policy set.
Acceptance criteria: the master inventory §2 row 24 agent-side items (idempotency (workflow_id,event_id),
  cooldown, SSRF guards, safe override/disable lanes).
Final status: NO MODULE ROOT FOUND — CONFIRMED; PARTIAL CROSS-CUTTING SUBSTRATE (the 33-event inventory +
  the outbox/template delivery lane, precisely bounded).
```

## 3. Deeper Catalog/Search/Engagement/Analytics audits — the first-hand coverage snapshot

The event/page-level disciplines that exist today, each verified first-hand:

| Discipline | First-hand evidence at `e58ad96` | Named gaps (the per-module work items) |
|---|---|---|
| Analytics event taxonomy | AnalyticsRules::NAME_MAP — 7 rename/identity mappings (`order.fulfilled`, `payment.succeeded/failed` (identity), `delivery.download_requested` (identity), `delivery.download_completed→download_succeeded`, `catalog.product_submitted_for_review→creator.product_submitted`, `catalog.product_approved/rejected→moderation.*`) + the default passthrough; the wildcard DomainEventRecorder (failure-isolated); the direct-recorded seam list: `catalog.product_viewed`, `catalog.specimen_interacted`, `cart.item_added`, `delivery.download_failed`; retention: `retention:prune-analytics` daily, RETENTION_DAYS 365 (TBD-marked), SAMPLE_RATE 1.0 (TBD-marked) | the §6.12 taxonomy is coded — the DEEPER audit (every required event firing in real journeys, PII allowlist/scrubbing per-event, consent integration, deduplication) remains per-journey work (master inventory row 25) |
| Bounded pagination | `app/Common/Pagination/PageRequest` — the shared VO clamps page (min 1) and perPage (DEFAULT_PER_PAGE fallback below 1, MAX_PER_PAGE cap above), used by the list queries (PublicCatalogQuery, CreatorProductsQuery, SearchProductsQuery over PageResult) | the full pagination/filter/sort/EXPLAIN audit across ALL list endpoints (Catalog + Search + Engagement moderation + Admin lists) — master inventory rows 2/3 |
| Cache invalidation | `app/Common/Cache/CacheNamespaces` + **12 Catalog bump sites** — every visibility/shape transition bumps: PublishProduct, ArchiveProduct, DecideProduct (approve/reject/request-changes), ResolveSuspension, SaveFontMetadata, AssignProductTaxonomy, CreateTaxonomyValue, DeleteCollection, UpdateCollection (+ the three cached queries) | the master inventory row 2 item "verify EVERY visibility transition invalidates the correct namespaces" is evidenced for the Catalog write surface; the deeper drift/EXPLAIN audit remains |
| Search surfaces | SearchProductsQuery emits analytics per query (SearchPerformed); the relevance/performance staging gate is PV-08 | the fake-adapter tests ≠ relevance proof (master inventory row 3, unchanged) |
| Engagement | ADR-0026 scope (verified-purchase reviews, moderation/report workflow, owner wishlists) | the direct-route/IDOR + moderation-permission path audit remains (row 4) |

## 4. Cart/Checkout/Order/License/Delivery — the negative-path & concurrency coverage snapshot

First-hand counts at `e58ad96` (test methods across each module's unit/feature/integration suites; the negative-flavored count = methods matching the refusal/invalid/expired/bound/cross-ownership vocabulary):

| Module | Total test methods | Negative-path-flavored | Concurrency coverage |
|---|---:|---:|---|
| Cart | 51 | 13 | the mysql-concurrency suite covers expiry + the shared financial matrix |
| Checkout | 79 | 17 | checkout:expire-sessions lane + ExpiryConcurrencyTest |
| Order | 56 | 10 | order:expire + the refund/settlement concurrency matrix |
| License | 79 | 25 | entitlement issuance races (IssueEntitlements idempotency) |
| Delivery | 49 | 20 | delivery:expire-grants + ExpiryConcurrencyTest |

The dedicated `tests/mysql-concurrency/` suite: **9 test files** (ExpiryConcurrencyTest, FinancialScaleMeasurementTest, PayoutConcurrencyTest, RefundAllocationConcurrencyTest, RefundConcurrencyTest, RefundInitialLeaseConcurrencyTest, ResetPasswordConcurrencyTest, SettlementConcurrencyTest, VerifyEmailConcurrencyTest) — MysqlConcurrency 37/2291 green at the code-identical tree (CI 52302164658).

**Honest gap statement:** the snapshot establishes the tracked baseline (the counts above are the denominators); the "FULL negative-path and concurrency matrix" (every guard × every state × every crossing) remains a per-module work item — the master inventory rows 10/13/14/18/19 agent-side columns stand unchanged. No claim of full-matrix completion is made or implied.

## 5. Wave D closure status

Both missing-domain lanes evidenced (Content NO ROOT CONFIRMED at content level; Automation NO ROOT CONFIRMED with the 33-event substrate + outbox delivery lane bounded); both deeper-audit lanes delivered as first-hand coverage snapshots with named gaps and tracked baselines. Zero code/schema/workflow paths; PK/FK posture unchanged; no credentials; HARN-01..08 frozen; HARN-09 runtime stays OPEN/owner-blocked. Implementation of Content/Automation is owner-policy-gated; the deeper-audit continuations are per-module work items selectable by the owner/agent in any future batch.
