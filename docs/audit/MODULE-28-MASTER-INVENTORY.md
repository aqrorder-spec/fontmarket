# Module 28-Module Master Inventory — Repository-Wide Re-audit (Wave A)

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main` · **Audited HEAD:** `6b08565` (Wave A documentation reconciliation, 2026-12-28)
**Architecture source (owner-supplied):** `global_architecture_production_readiness_source_of_truth_28_modules.md` (28 target domains) · **Operating-model source:** `MARKETPLACE-OPERATING-MODE-ARCHITECTURE.md`
**Mandate:** the §13 repository-wide re-audit of [HARN-11-RESIDUAL-REMEDIATION-H11-T06.md](HARNESS/HARN-11-RESIDUAL-REMEDIATION-H11-T06.md) (§13.10 Wave A); plan [docs/plans/2026-12-28-audit-wave-a-28-module-doc-reconciliation.md](../plans/2026-12-28-audit-wave-a-28-module-doc-reconciliation.md).
**Current CI evidence (code-carrying):** ci.yml [52283553054](https://github.com/aqrorder-spec/fontmarket/actions/runs/52283553054) @ `9a7f2b8` — Tests **2135/9707** + 37 env-gated skips, Security 260/834, MysqlConcurrency 37/2293, migrations:gate 3× PASSED, composer audit 0; the baseline-verification pair at `0648c53`: [52173695775](https://github.com/aqrorder-spec/fontmarket/actions/runs/52173695775) (CI) / [52173695797](https://github.com/aqrorder-spec/fontmarket/actions/runs/52173695797) (harness); the Wave-A closure push (docs-only) [52287151418](https://github.com/aqrorder-spec/fontmarket/actions/runs/52287151418) / [52287151428](https://github.com/aqrorder-spec/fontmarket/actions/runs/52287151428). Harness posture: HARN-09 static contract PASS, runtime matrix **BLOCKED — REGISTRY ACCESS** (HARN-10, owner-side prerequisite); HARN-11 T06 classifier FIXED-CI / AGENT-SIDE COMPLETE.

**Method and confidence boundary:** this inventory compares the owner-supplied 28-domain SSOT and the operating-mode architecture against the recursive Git tree at `6b08565` (module-root counts re-taken first-hand; the ten missing domains re-probed by a read-only keyword discovery over `app/ modules/ Common/ routes/`), the module evidence matrices, the SDD Ledger/ADR register, and the current workflow conclusions. It is a **repository-wide inventory and evidence reconciliation** — not a line-by-line audit of every controller branch, SQL statement, migration rollback, browser interaction or production provider; those deeper checks stay per-module agent-side work items (§2). CI evidence is agent-side evidence, never owner/production verification.

**Status vocabulary:** `PRESENT — CI EVIDENCE` (root + tests + green CI; not owner-verified) · `PRESENT — BLOCKED` (root exists; policy/production/verification gates open) · `PRESENT — PARTIAL` (shared control-plane surface only) · `NO MODULE ROOT FOUND` (no matching standalone root — *not* a claim that zero related code exists anywhere; cross-cutting primitives are recorded as partial evidence) · `OWNER DECISION REQUIRED` · `PRODUCTION VERIFICATION REQUIRED`.

## 1. Module-root inventory (first-hand at `6b08565` — 18 roots)

Counts below are the first-hand module-root file/migration/test-path counts (the §13 uploaded re-audit's wider counting basis differs; this inventory records the module-root basis):

| Module root | Files | Migrations | Test-path files | Status (initial) |
|---|---:|---:|---:|---|
| Admin | 20 | 1 | 7 | PRESENT — CI EVIDENCE |
| Analytics | 24 | 1 | 11 | PRESENT — CI EVIDENCE |
| Asset | 122 | 5 | 46 | PRESENT — BLOCKED (live infrastructure proof) |
| Cart | 31 | 1 | 6 | PRESENT — CI EVIDENCE |
| Catalog | 115 | 4 | 29 | PRESENT — CI EVIDENCE |
| Checkout | 37 | 3 | 10 | PRESENT — CI EVIDENCE |
| Creator | 37 | 1 | 7 | PRESENT — CI EVIDENCE |
| Delivery | 37 | 2 | 10 | PRESENT — BLOCKED (real S3 staging drill) |
| Engagement | 58 | 3 | 13 | PRESENT — CI EVIDENCE (ADR-0026 activation; run `51122232125` @ `c6959ad`; the MODULE-EVIDENCE.csv `MISSING` row is corrected this batch — see §7) |
| Finance | 87 | 4 | 18 | PRESENT — BLOCKED (owner policy / transfer verification) |
| Identity | 37 | 3 | 9 | PRESENT — CI EVIDENCE |
| License | 43 | 2 | 8 | PRESENT — BLOCKED (policy decisions) |
| Notification | 31 | 1 | 8 | PRESENT — BLOCKED (SMTP production proof) |
| Order | 48 | 2 | 7 | PRESENT — CI EVIDENCE (refund policy open) |
| Payment | 116 | 7 | 27 | PRESENT — BLOCKED (PayPal / IDR owner verification) |
| Promotion | 29 | 1 | 4 | PRESENT — CI EVIDENCE (coupon core) |
| Search | 18 | 0 | 8 | PRESENT — CI EVIDENCE (relevance/performance staging gate) |
| Settings | 14 | 0 | 5 | PRESENT — PARTIAL (marketplace operating-mode control plane not evidenced) |

The tree contains **18 module roots, not 28**. The ten target domains with no standalone root: `Content`, `Localization`, `Services Marketplace`, `Marketing`, `Tax / Compliance`, `Support / Dispute`, `Integration Hub`, `Developer / Public API`, `Automation`, `Operations`.

**Read-only discovery evidence (§13.5 discipline, executed 2026-12-28 at `6b08565`):** keyword sweep over `app/ modules/ Common/ routes/` (php only) — `gig|service_contract|brief|proposal` → zero implementation hits (English-word false positives only); `blog|article|editorial` → storefront catalog views only (no Content domain); `fx_rate|exchange_rate|locale|translation` → CI4 config + Money only (no FX snapshot persistence); `tax_rate|vat|ppn|jurisdiction` → "taxonomy"-prefix + migrations-gate hits only; `support_ticket|dispute` → the Order domain's `OrderDisputed` event + PayPal dispute-status vocabulary inside Payment webhook handling (no Support module); `api_key|connector` → zero; `workflow_rule|rule_engine` → zero; `operating_mode|OperatingMode|CapabilityRegistry|MarketplaceConfiguration|MULTI_VENDOR` → **zero (MOM not implemented — §4)**; `utm|affiliate|attribution|referral` → view form fields only. Conclusion: the ten domains stay `NO MODULE ROOT FOUND` until a per-domain discovery proves otherwise; several are partially served by shared primitives (recorded as partial/cross-cutting evidence, never as a complete domain).

## 2. Master 28-module gap matrix

"Agent-side" = executable and provable in-repository without production credentials. "Owner-side" = decisions/policy/live evidence an implementation agent must not fabricate.

| # | SSOT module | Repository status | Agent-side gap / next action | Owner-side gap / required decision |
|---:|---|---|---|---|
| 1 | Identity | PRESENT — CI EVIDENCE | Source-level review of token-consume concurrency, session invalidation, privileged MFA enrollment/challenge, recovery and rate-limit coverage (MFA evidence is policy-unit level, not end-to-end enrollment proof). | Verify staging cookie/header/session posture; decide privileged MFA policy/provider; real SMTP verification for verification/reset email. |
| 2 | Catalog | PRESENT — CI EVIDENCE | Trace all public/creator/admin read-write paths; verify every visibility transition invalidates the correct cache namespaces; complete pagination/filter/sort/EXPLAIN audit across all list endpoints. | Approve moderation operating procedure; verify real storefront pagination/cache behavior under staging traffic. |
| 3 | Search | PRESENT — CI EVIDENCE | Audit MySQL FULLTEXT query, currency-aware price filter/sort, stable ordering, index coverage, edge-query and fallback behavior (fake-adapter tests are not production-relevance proof). | Review relevance/ranking on representative font catalog data; approve search performance target + staging load result. |
| 4 | Engagement | PRESENT — CI EVIDENCE | Keep scope aligned to ADR-0026 (verified-purchase reviews, moderation/report workflow, owner wishlists); audit direct-route/IDOR, pagination and moderation permission paths; no social follow/feed without a new scope decision. | First live moderation exercise; grant/verify `engagement.reviews.moderate`; approve production moderation ownership/policy. |
| 5 | Content / Blog | NO MODULE ROOT FOUND | Create the dedicated domain only after discovery confirms no equivalent implementation: article/type-specimen showcase/landing pages, slug uniqueness, HTML sanitizer, scheduled publishing, SEO metadata, cache invalidation, routes, persistence and security tests (CNT-001/002). | Editorial roles, content lifecycle, publication/review policy, SEO ownership, takedown/retention rules, allowed embed/media policy. |
| 6 | Localization / Multi-Currency | NO MODULE ROOT FOUND (partial money/currency primitives) | Build locale resolution, translation catalog/fallback, FX provider port, versioned `fx_rate_snapshots`, deterministic rate lock at checkout, rounding and ledger reconciliation tests. `SupportedCurrencies` alone is not a Localization domain. | Default currency (`DEC-008`), supported locales, FX source/freshness, conversion policy; resolve `DEC-IDR-PAYMENT-ROUTE` (PayPal's unsupported IDR route); no invented conversion/fallback. |
| 7 | Creator | PRESENT — CI EVIDENCE | Audit application state transitions, row locks, profile ownership, payout-profile encryption, cross-module Finance contract; KYC workflow only after policy is supplied. | KYC requirements and verification operator (`DEC-014`); align onboarding/payout eligibility with Finance policy. |
| 8 | Asset | PRESENT — BLOCKED | M11–M15 recorded AGENT-SIDE COMPLETE (the ASSET-S3 wave closure); preserve those closures; re-run the local proof; keep WOFF2 toolchain pin/license, cleanup recovery, preview and manifest regression covered. HARN-09 live MinIO exact-image matrix remains blocked/skipped. | Production proof: private S3 bucket/IAM/BPA/versioning, real ClamAV/EICAR/outage drill, CDN/Cloudflare topology/CORS/cache/browser font loading, staging load/cost, exact-pinned-image MinIO proof. Credentials never in chat. |
| 9 | Services Marketplace | NO MODULE ROOT FOUND | Design + implement service gigs, custom briefs/proposals, immutable `service_contract_snapshot`, milestones, revision cap, escrow integration contracts, deliverable-to-Asset flow, IP/license issuance, dispute-safe auto-release; state-machine/concurrency/ledger/e2e local tests. | Service categories, scope/revision/timeline rules, IP assignment/buyout terms, escrow release SLA, dispute resolution, cancellation/refund and tax treatment. |
| 10 | Cart | PRESENT — CI EVIDENCE | Audit atomic quantity upsert, price revalidation at checkout, TTL cleanup race, ownership, coupon interactions, MySQL/MariaDB concurrency/EXPLAIN evidence. | Cart expiry/abandoned-cart policy; verify repricing/concurrency on staging-like database/load. |
| 11 | Promotion | PRESENT — CI EVIDENCE (coupon core) | Keep coupon core separate from Marketing; audit reservation/rollback under concurrent checkout, currency match, redemption uniqueness, coupon snapshot immutability. Campaign/affiliate features are not proven by coupon CRUD. | First live coupon rules, discount limits, eligible products/licenses, stacking, funding source, campaign launch controls. |
| 12 | Marketing | NO MODULE ROOT FOUND | Implement attribution/session capture, UTM/referral/affiliate tracking, campaign and lead-capture contracts, PII-minimized storage, commission eligibility, refund reversal, consent guards and tests; do not duplicate Promotion coupon logic. | Affiliate model/commission rate, attribution window, referral terms, campaign consent/privacy policy, fraud rules, payout linkage (DEC-010/011). |
| 13 | Checkout | PRESENT — CI EVIDENCE | Audit the complete state machine, deterministic idempotency, coupon reservation, currency/tax snapshot extension points, retry/replay, no-partial-write behavior (guest checkout is currently the safe authenticated-only subset). | Ratify guest checkout (`DEC-009`); decide default currency (`DEC-008`) and the IDR payment route before enabling affected orders. |
| 14 | Order | PRESENT — CI EVIDENCE | Audit all state transitions, expiry/cancel races, order snapshots, partial/full refund interactions, outbox and entitlement side effects; preserve one serialization point and immutable history. | Refund/cancellation/revocation policy (`DEC-012`) and customer-facing policy/exception handling. |
| 15 | Payment | PRESENT — BLOCKED | Audit provider capability preflight, server-side capture, webhook signature verification, event uniqueness, refund identity/retry/reconciliation, transaction boundary; keep mock tests explicitly labelled MOCK. | PayPal sandbox approve/capture/webhook/refund/reconciliation drills; secure secret-manager provisioning; decide the IDR route (`DEC-IDR-PAYMENT-ROUTE`); no production credentials in chat. |
| 16 | Finance | PRESENT — BLOCKED | Continue repository-level double-entry/conservation, settlement/refund allocation, retry recovery, payout claim/lease, reconciliation and idempotency audit; every ledger mutation must have a unique business anchor and balanced debit/credit. | Default currency; commission model (`DEC-010`); payout schedule/minimum/hold/provider (`DEC-011`); KYC dependencies (`DEC-014`); tax treatment; refund policy (`DEC-012`). External payout transfer/reconciliation stays open until owner/provider verification. |
| 17 | Tax / Compliance | NO MODULE ROOT FOUND | Implement tax jurisdiction/rule ports, tax profile data, calculation snapshots at checkout, invoice records, tax liability ledger mapping, creator tax documentation workflow, deterministic tests; never infer legal rates or filing obligations. | Operating jurisdictions, tax registrations/nexus, VAT/GST/PPN treatment, invoice requirements, W-8/W-9 applicability, retention and compliance ownership with qualified tax/legal review. |
| 18 | License | PRESENT — BLOCKED | Audit license-template versioning, order-time immutable license snapshot, per-tier format/style-pack filtering, entitlement lifecycle, IP transfer certificate, revocation side effects. | License taxonomy/terms (`DEC-013`); refund/revocation/dispute policy (`DEC-012`); no invented legal grant language or custom-service IP ownership. |
| 19 | Delivery | PRESENT — BLOCKED | Audit one-time grant issue/redeem concurrency, expiry, digest-only storage, entitlement re-check, streaming bounds, pack manifest consistency, refund revocation; keep tests distinct from real S3 verification. | Staging drill against private S3: authorized download, replay/second redemption, expiry, revoked entitlement, large-pack behavior. |
| 20 | Support / Dispute | NO MODULE ROOT FOUND | Implement ticket lifecycle, actor/ownership scope, assignment, evidence, SLA timers, dispute state machine, escalation, audit trail, explicit contracts to Order/Payment/Services Marketplace/Finance; dispute opening must freeze service escrow auto-release. | Support roles, SLA/coverage, evidence retention, dispute outcomes, chargeback handling, refund authority, escalation policy. |
| 21 | Integration Hub | NO MODULE ROOT FOUND | Implement connector registry, encrypted credential references/vault adapter, inbound HMAC + timestamp/replay protection, outbound signed delivery, idempotency, SSRF protection, timeout, retries, circuit breaker, audit (the External Integration Plan is documentation, not an implementation). | Allowed providers/connectors, data-sharing purpose, retention/consent, credential provisioning/rotation owner, webhook endpoint ownership, vendor contracts. |
| 22 | Developer / Public API | NO MODULE ROOT FOUND | Implement versioned API routes, hashed scoped API keys/PAT, OAuth2 only if required, quota/rate limit, idempotency, error envelope, audit, license-verification endpoint; test scope escalation and token revocation. | Public API product policy, partner onboarding, scope catalog, quotas, SLA, support/security disclosure, developer terms. |
| 23 | Notification | PRESENT — BLOCKED | Audit template sanitization, outbox claim/retry/idempotency, DLQ/replay contract, template preview sandbox, event-to-template mapping (fake/null transport tests do not prove deliverability). | Configure SMTP through the secret manager; verify SPF/DKIM/DMARC, delivery, bounce/complaint handling, production queue observation. |
| 24 | Automation | NO MODULE ROOT FOUND | Implement immutable default website workflows + a declarative custom-rule engine (JSON AST only — no `eval`, arbitrary PHP, or raw SQL), trigger/action allowlists, idempotency `(workflow_id,event_id)`, safe override/disable, cooldown, SSRF guards. | Default workflow catalog, message cadence/quiet hours, permitted actions, rule publish authority, override governance, consent requirements. |
| 25 | Analytics | PRESENT — CI EVIDENCE | Audit event taxonomy coverage across storefront and business flows, PII allowlist/scrubbing, deduplication, consent integration, retention windows, aggregate consistency (dashboard/funnel tests do not prove every required event fires in real journeys). | Analytics consent/legal basis, retention period, attribution definitions, report metrics, access to sensitive aggregates. |
| 26 | Operations | NO MODULE ROOT FOUND (operational primitives cross-cutting) | Inventory `app/Commands`, scheduler tasks, health/readiness endpoints, queue and harness before creating a module; implement missing liveness/readiness checks, scheduler heartbeat, DLQ inspection/replay with RBAC, safe maintenance/drain, metrics, alerting, runbooks. | On-call ownership, alert thresholds, incident severity/SLA, maintenance windows, retention, backup/restore cadence, production monitoring responsibility. |
| 27 | Admin & Audit | PRESENT — CI EVIDENCE | Audit privileged mutation surfaces beyond the read/monitor-focused Admin module; every critical action needs permission + audit event; verify pagination, redaction, JSON-truncation validity, no secret leakage. | Admin role separation, maker-checker matrix, moderation/finance operator authority, audit retention, first live moderation exercise. |
| 28 | Settings | PRESENT — PARTIAL | Current module = settings catalog/service + generic admin routes. Implement/integrate versioned marketplace configuration, code-defined capability registry, resolver/guard, config publication, optimistic concurrency, audit/outbox, cache propagation, safe transition preflight. | Confirm initial active mode (`SINGLE_VENDOR`/`MULTI_VENDOR`), capability defaults, seller onboarding/ownership policy, transition approvers, accepted operational risk. |

## 3. The ten missing domain boundaries — implementation backlog

Priority per §13.5 (a recommended order, not a claim of owner approval): **P0 (money/legal/domain blockers):** Localization/FX, Tax/Compliance, Services Marketplace escrow, Support/Dispute, the marketplace operating-mode control plane, the Marketing-to-Finance commission contract. **P1 (external platform surface):** Integration Hub, Developer/Public API, Operations control plane. **P1/P2 (growth/editorial):** Content/Blog, Automation. Before creating ANY of them: run a read-only discovery against `app/`, `modules/`, `Common`, routes, migrations, jobs, events and tests; reuse existing contracts where they genuinely satisfy the domain requirement; do not duplicate outbox/audit/queue/money/storage/authorization infrastructure.

## 4. Marketplace Operating Mode — cross-cutting audit

Required per the owner-supplied architecture: one shared marketplace implementation with two registered modes (`SINGLE_VENDOR`, `MULTI_VENDOR`), a code-defined capability registry, centralized capability resolution, separate authorization/domain invariants, controlled transitions, credentialless testing. **Repository evidence (first-hand):** `modules/Settings` exists (generic admin settings routes + catalog/service); the audited tree contains **no** `OperatingMode`, `CapabilityRegistry`, `MarketplaceConfiguration`, `MarketplaceModeTransition` or `Marketplace` paths (the discovery grep returned zero); the existing Settings implementation is NOT proof that mode transitions and capability enforcement exist.

| Checkpoint | Scope | Disposition | Agent-side acceptance |
|---|---|---|---|
| MOM-00 | Read-only discovery | OPEN — required first | Map settings, migrations, routes, permissions, service registration, cache, outbox, audit, seller code, jobs, tests |
| MOM-01 | Mode/capability registry | NOT EVIDENCED | Immutable mode value object; code-defined capability registry; dependency validation; unit tests |
| MOM-02 | Persistence/versioning | NOT EVIDENCED | Versioned config, overrides, transition records, idempotency, concurrency, additive-only migrations |
| MOM-03 | Resolver/enforcement | NOT EVIDENCED | Central resolver/guard used by HTTP, application use cases, workers, CLI, scheduler, event consumers |
| MOM-04 | Dynamic navigation | NOT EVIDENCED | Server-side page registry; mode/capability/permission projection; direct-endpoint denial tests |
| MOM-05 | Single → Multi | NOT EVIDENCED | Preflight, impact report, maker-checker approval, idempotent execution, lock, outbox, postconditions |
| MOM-06 | Multi → Single | NOT EVIDENCED | Block active sellers, pending applications, owned products, unsettled balances, payouts, commissions, disputes, running jobs; safe disposition/recovery |
| MOM-07 | Cache/events/operations | NOT EVIDENCED | Version-aware cache, stale-event rejection, idempotent consumers, drift metrics, recovery |
| MOM-08 | Full regression | NOT EVIDENCED | Both modes, MySQL 8.4, MariaDB, security, performance, migration, evidence review |

Owner-side decisions: initial active mode; launch-scope seller capabilities + defaults; seller ownership/commission/settlement/payout/dispute policy before enabling multi-vendor financial capabilities; maker-checker roles for mode transitions and critical capability changes; the multi→single disposition policy. Guardrails: no speculative `seller_id` columns; no direct `operating_mode` update as the transition mechanic; menu visibility/feature flags never substitute for application/domain enforcement.

## 5. Owner decision register (reconfirm before any release — never silently convert a code default into a decision)

`DEC-008` default currency · `DEC-009` guest checkout · `DEC-010` commission model · `DEC-011` payout schedule/minimum/hold/provider · `DEC-012` refund/revocation policy · `DEC-013` license taxonomy · `DEC-014` KYC · `DEC-IDR-PAYMENT-ROUTE` (PayPal does not support IDR on its documented capability list — decide USD-only restriction, an approved conversion/settlement policy, or another provider) · Content/editorial policy · Tax policy · Services policy · API/integration policy · Operating mode (initial mode, capability defaults, transition approvers, seller disposition rules). Full module mappings in the SDD Ledger decision rows.

## 6. Production-verification register (OPEN until real evidence; owner-controlled)

| ID | Domain(s) | Verification | Status |
|---|---|---|---|
| PV-01 | Payment | PayPal sandbox approve → server capture → verified webhook → reconciliation/refund | OPEN |
| PV-02 | Payment / Localization | IDR route behavior (owner decision + matching staging evidence) | OPEN |
| PV-03 | Asset | Private S3 IAM/BPA/versioning, real ClamAV clean/EICAR/outage | OPEN |
| PV-04 | Asset / Delivery | Real private S3 download, CDN/CORS/cache, browser font loading | OPEN |
| PV-05 | Asset / Harness | HARN-09 exact pinned-image runtime matrix (registry-accessible live artifact; no skipped case counts as a pass) | BLOCKED — registry access |
| PV-06 | Notification / Identity | SMTP deliverability, sender DNS, bounce/complaint | OPEN |
| PV-07 | Finance | Real payout transfer/reconciliation after provider/policy decision | BLOCKED — DEC-011 |
| PV-08 | Search / Catalog / Cart | Staging catalog relevance, pagination, concurrency (query plans, p95/load, deterministic checks) | OPEN |
| PV-09 | Analytics | Consent + event coverage in real user journeys | OPEN |
| PV-10 | Operations | Backup/restore, scheduler, queue/DLQ, alerts, maintenance/drain | OPEN |
| PV-11 | All 28 | Staging smoke + production release checklist | OPEN |

## 7. Wave A documentation reconciliation record (this batch)

| File | Action (append-only / evidence-refresh) |
|---|---|
| `docs/audit/implementation/MODULE-EVIDENCE.csv` | Engagement row corrected `MISSING` → `VERIFIED-CI` with the actual route/controller/application/domain/migration/test evidence + an in-row SUPERSEDED note (ADR-0026). |
| `docs/audit/implementation/IMPLEMENTATION-LEVEL-AUDIT.md` | Header SUPERSEDED block: audited-commit `24c1842` + the "Engagement absent" finding superseded; body preserved as the historical record; current authority = MODULE-EVIDENCE.csv + this inventory. |
| `docs/audit/MODULE-COMPLETION-MATRIX.md` | Header Wave A block: the 18-root matrix stays; the ten additional domains + MOM tracked here (§1–§4 pointers); ladder restated. |
| `docs/audit/MODULE-RELEASE-GATES.md` | Header Wave A block: code-carrying evidence re-based to `52283553054` @ `9a7f2b8` (history preserved); agent-side CI vs owner-side verification distinction + current harness posture. |
| `docs/audit/MODULE-FLOW-ACCEPTANCE.csv` | The evidence table's `ci_run` column refreshed `51044926139` → `52283553054` (test paths and verdicts unchanged; the full suite executed green on the new run — 2135/9707 + 37 skips). |
| `docs/audit/OWNER-VERIFICATION-CHECKLIST.md` | Header Wave A block: §A evidence re-based with history preserved; §B–§D remain owner-only. |
| `docs/audit/MODULE-CREDENTIAL-REGISTER.md` | No change (no new provider adapters/policies landed; credential names are never invented for unimplemented adapters). |

**Non-negotiables honored:** no credentials requested/pasted/committed; a mock-passing test is not a provider integration pass; a green workflow with a skipped runtime matrix is not a runtime pass; no production gap closed without staging/production evidence + owner approval; HARN-01..08 frozen; HARN-09 registry gating and fail-closed evidence semantics preserved; historical audit records superseded with explicit markers, never silently rewritten. **Closure rule:** this inventory does not claim all 28 modules production-ready nor that every source-level branch was re-audited; each module moves to a stronger status only with its detailed source/test evidence and applicable owner/production gates attached.

## 8. Wave B discovery block (append-only, 2026-12-28 — HEAD `a34d23a`)

The §13.10 Wave B (P0 shared-domain gaps) read-only discovery is complete: [WAVE-B-P0-DOMAIN-GAP-DISCOVERY.md](WAVE-B-P0-DOMAIN-GAP-DISCOVERY.md) holds the six full evidence-template rows, the §0 sweep record, the financial consistency + schema-contract re-run lane, and the remediation sequencing. Dispositions confirmed or corrected against this inventory:

| Domain (row) | Wave B disposition |
|---|---|
| Localization / Multi-Currency (#6) | NO MODULE ROOT FOUND — **CONFIRMED** (FX persistence zero; Money/SupportedCurrencies/locale-config primitives mapped; DEC-008 + FX policy gate the build) |
| Tax / Compliance (#17) | NO MODULE ROOT FOUND — **CONFIRMED** (the `tax\|vat\|ppn\|invoice` hits resolve to the Taxonomy\* prefix only; zero cross-cutting primitives) |
| Services Marketplace (#9) | NO MODULE ROOT FOUND — **CONFIRMED** (zero genuine hits; the apparent test hits were "FINAL milestone" comments + a `gIg` substring artifact) |
| Support / Dispute (#20) | NO MODULE ROOT FOUND — **CONFIRMED**; cross-cutting vocabulary precisely bounded (the single terminal `OrderStatus::DISPUTED` + `markDisputed` + webhook record-only + the License issuance gate; NO freeze primitive exists to freeze — consistent with the escrow absence in #9) |
| Marketing (#12) | attribution = NO MODULE ROOT FOUND — **CONFIRMED**; the **commission engine itself EXISTS** (FIN-001/002: `commission_rules` + currency-scoped resolution + order-time snapshot + double-entry booking + refund adjustment; DEC-010 TBD, fee=0 posture) — the true gap is the attribution capture + eligibility linkage, never a second money engine |
| Operating Mode (§4) | MOM-00 mapping half **CLOSED** by the discovery (the Settings module = catalog/service plane only; zero mode/capability/seller code); MOM-01..08 stay NOT EVIDENCED behind the owner decision set |

Two §1 discovery phrasing artifacts corrected append-only in the Wave B doc §8: the `utm|...` "view form fields only" line (the hits were `inputmode` substrings — zero genuine UTM surface) and the "PayPal dispute-status vocabulary" line (the webhook map has no dispute events; chargebacks arrive via the operator-side `markDisputed` transition).

Financial consistency + schema-contract re-run: the manifest posture (41 files / 75 tables / 64 PK / 61 UNIQUE / **98 FK** / 54 indexes / `known_gaps: []`; gate floors 75/72/40) re-verified, with a `schema-contract-matrix.yml` dispatch at the Wave B batch HEAD recorded in the closure commit; the mysql-concurrency financial matrix (incl. `FinancialScaleMeasurementTest`) is evidenced at the code-identical tree (CI 52302164658 @ `e39cff6`). Zero migration paths changed — PK/FK property changes: none.

## 9. Waves C + D discovery block (append-only, 2026-12-28 — HEAD `e58ad96`)

The §13.10 Waves C+D (executed as one loop batch, the user's go "lanjut wave C-D loop"): full rows in [WAVE-C-P1-EXTERNAL-PLATFORM-OPERATIONS-DISCOVERY.md](WAVE-C-P1-EXTERNAL-PLATFORM-OPERATIONS-DISCOVERY.md) and [WAVE-D-STOREFRONT-GROWTH-DEEP-AUDITS.md](WAVE-D-STOREFRONT-GROWTH-DEEP-AUDITS.md).

| Lane (row) | Disposition |
|---|---|
| Integration Hub (#21) | NO MODULE ROOT FOUND — **CONFIRMED**; one bounded primitive: the payment-scoped inbound webhook lane (PayPal verifyWebhook + event uniqueness + redaction) — the pattern reference, never the reuse surface |
| Developer / Public API (#22) | NO MODULE ROOT FOUND — **CONFIRMED** (zero /api/ segments across all 19 route files; the only rate limiting = the Identity auth-route filter — an auth-abuse control, not a public-API quota system) |
| Operations (#26) | The operational-primitive inventory is **CLOSED** (23 spark commands / 13 scheduler entries / healthz / the 7 runbooks / queue-provisioned-but-unused mapped first-hand); named gaps stay: deep readiness probe, DLQ inspection/replay with RBAC, scheduler heartbeat, metrics/alerting, safe maintenance/drain — behind PV-10 + owner decisions. **Runbook count drift found + remediated in-batch**: 31 files/18 ns; 64 tables/81 FK/109 unique → refreshed first-hand (48 files/19 namespaces; 75 tables/102 FK/137 unique) from the code-carrying CI log (run 52302164658 tests job) |
| Notification/SMTP + Asset/Delivery staging | owner-run-only boundary confirmed (PV-04/PV-06); agent-side evidence stands; unchanged |
| Content / Blog (#5) | NO MODULE ROOT FOUND — **CONFIRMED at content level** (every `article` = the HTML element; `editorial` = a placeholder example) |
| Automation (#24) | NO MODULE ROOT FOUND — **CONFIRMED**; the substrate bounded: 33 domain events across 11 modules + the outbox/template delivery lane (a future rule engine composes these, never duplicates them) |
| Deeper Catalog/Search/Engagement/Analytics audits | first-hand coverage snapshot delivered (the AnalyticsRules taxonomy + NAME_MAP; PageRequest bounded-pagination clamps; the 12 Catalog CacheNamespaces bump sites) with the named per-module gaps — rows 2/3/4/25 agent-side columns stand |
| Cart/Checkout/Order/License/Delivery full matrix | first-hand coverage baseline recorded (51/79/56/79/49 total test methods; 13/17/10/25/20 negative-flavored; the 9-file mysql-concurrency suite) — the full-matrix audit remains the per-module work item; rows 10/13/14/18/19 unchanged |

Zero code/schema/workflow paths in the batch; PK/FK posture unchanged (the Wave B matrix dispatch 52307914192 @ 8a9f768 stands as the 3/3-green evidence — the migration set is unchanged since, proven by diff). HARN-09 runtime stays OPEN/owner-blocked.
