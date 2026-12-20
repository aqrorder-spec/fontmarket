# SDD Ledger — Spec-Driven Development Decision & Status Ledger

> Single running ledger of every engineering decision, deviation, risk, and checkpoint status for FontMarket MVP. Companion to `docs/SPEC.md` + `docs/PLAN.md`. Update rule: no decision is silent; no checkpoint claims `DONE` without evidence (PRD §0.3, §27.8).

## 0. Client-directed waivers (authoritative, 2026-12-18 session)

| ID | Waiver | Consequence |
|---|---|---|
| WAV-01 | Test suite is authored but **not executed** in the authoring environment (client: "create all code and test, hanya skip pengujiannya"). | All checkpoints → `NEEDS_REVIEW` (PRD §27.8). CI workflow ships to run suite on owner side. |
| WAV-02 | Branch-per-module + PR; PRs merged by the agent as progress log. | PR audit trail = progress log; owner can revert/re-review any module independently. |

## 1. Decision log (technical ADRs; business TBDs remain OPEN)

| ADR | Decision | Status | Rationale / risk |
|---|---|---|---|
| ADR-0001 | PHP 8.4 + CodeIgniter 4.7.x (composer-locked) | PROPOSED | PRD §23.1 baseline; verify exact 4.7.x at install. |
| ADR-0002 | MySQL 8.4 primary database | PROPOSED | PRD suggestion; utf8mb4; FULLTEXT for MVP search. |
| ADR-0003 | CI4 server-rendered views + Vite; progressive enhancement | PROPOSED | PRD DEC-004 suggestion; SEO-first; no SPA in MVP. |
| ADR-0004 | Queue = codeigniter4/queue, **database driver** for MVP | PROPOSED | Redis deferred (DEC-017); isolated queue later. |
| ADR-0005 | Shield for auth/session/roles | PROPOSED | PRD AUTH section; no custom password/session code. |
| ADR-0006 | Payment = `PaymentGatewayInterface` + fake/sandbox adapters; **provider choice stays TBD (DEC-006)** | PROPOSED | No business decision baked; Midtrans/Xendit adapters are config-selectable. |
| ADR-0007 | Storage = `ObjectStorageInterface`; local adapter default, S3 adapter (SigV4) behind config; provider TBD (DEC-015) | PROPOSED | dev-safe, prod-ready seam. |
| ADR-0008 | IDs: BIGINT auto-increment PKs; opaque public refs (slug/OpaqueId) | PROPOSED | Simpler joins; PRD §10.6 single-type rule. |
| ADR-0009 | Search: MySQL FULLTEXT MVP; `SearchIndexingPort` seam | PROPOSED | DEC-018 default; swap later. |
| ADR-0010 | Money: integer minor units + ISO-4217 code on every record | PROPOSED | PRD §6.9 no-float rule. |
| ADR-0011 | `outbox_events` owned by **Notification**; cross-module appends via `OutboxInterface` contract | PROPOSED | Preserves §8.3 table ownership. |
| ADR-0012 | `audit_logs` owned by **Admin**; cross-module writes via `AuditWriterInterface` | PROPOSED | Same. |
| ADR-0013 | Views centralized in `app/Views/{storefront,account,creator,admin}` per PRD §27.3 (module Presentation keeps controllers only) | PROPOSED | §27.3 explicitly names those paths. |
| ADR-0014 | Vendor API drift risk: code authored from documented CI4/Shield public APIs; first owner action = `composer install && php spark migrate && phpunit` verification gate | ACCEPTED-RISK | Mitigates untestable-authoring environment. |
| ADR-0015 | English for all repo docs/commits (client choice); PRD source docs kept in Bahasa Indonesia verbatim | ACCEPTED | Client instruction. |
| ADR-0016 | Platform skeleton based on the REAL appstarter v4.7.7 (client-uploaded zip with vendor/ as reference); stock composer.lock not committed because require adds shield/queue/tasks/settings; phpunit pinned ^10.5.16 | PROPOSED | Eliminates hand-guessed config drift; owner's first `composer install` generates the authoritative lock. |
| ADR-0017 | Commit `composer.lock` (the offline-lane resolution) for reproducible CI/deployments — supersedes the interim uncommitted-lock policy | ACCEPTED | ERN-9 decision; trade-offs documented (deliberate lock-refresh commits; PHP-bump refresh); vendor/ stays untracked. |

## 2. Business TBD register (NEVER decided by code)

DEC-001 (brand), DEC-002 (market), DEC-006 (gateway), DEC-008 (currency default), DEC-009 (guest checkout — authenticated-only enforced as safe subset), DEC-010 (commission model — rules table empty by default), DEC-011 (payout schedule/minimum/hold), DEC-012 (refund & revocation policy), DEC-013 (license taxonomy — templates data-driven, no invented terms), DEC-014 (KYC), DEC-019 (preview policy — conservative default: image/derivative only).

## 3. Checkpoint status (summary; details in CHECKPOINTS.md)

| Checkpoint | Status | Note |
|---|---|---|
| Phase 0 foundation docs | NEEDS_REVIEW | WAV-01 |
| Phase 1 platform skeleton | NEEDS_REVIEW | WAV-01 |
| Phase 2 creator & catalog | NEEDS_REVIEW | WAV-01 |
| Phase 3 asset & delivery | NEEDS_REVIEW | WAV-01 |
| Phase 4 commerce & payment | NEEDS_REVIEW | WAV-01 |
| Phase 5 finance & admin | NEEDS_REVIEW | WAV-01 |
| Phase 6 hardening | DEFERRED (post-MVP session) | |

## 4. Risk register (live)

| Risk | Sev | Mitigation | Owner step |
|---|---|---|---|
| Authored-not-run code defects | High | owner runs phpunit on receipt; CI workflow; NEEDS_REVIEW statuses | README §Verification |
| CI4 4.7/Shield API drift | Med | ADR-0014 install gate; adapters thin | first composer install |
| SigV4 signer correctness | Med | unit tests + local adapter default in dev | owner test run |
| FK ordering across separately-merged migrations | Med | fixed timestamp prefixes per PLAN §3 | migrate run |
| Guest-checkout ambiguity (DEC-009) | Low | authenticated-only enforced; explicit TBD note in checkout module | PO decision |
| Scope creep toward post-MVP | Med | Promotion/Engagement remain inert stubs | reviewer |

## 5. Change log

| Date | Change |
|---|---|
| 2026-12-18 | Ledger created; waivers WAV-01/02 recorded; ADR-0001..0015 proposed; phases mapped per PLAN. |
| 2026-12-20 (session 4) | ERN-4..ERN-10 execution batch opened (external-review backlog P1/P2): ERN-4 Catalog detail license-template batch read (`LicenseOptionQueryInterface::findMany`); ERN-5 Analytics aggregates moved to Infrastructure read repository + validated limit maximum; ERN-6 production storage/scanner posture fail-closed guard; ERN-7 render-path runtime instrumentation; ERN-8 CI frontend build `if: always()`; ERN-9 composer.lock commit decision (ADR-0017); ERN-10 requirement-ID traceability matrix. Scope note: the Application-layer `db()` ban targets read-model Queries (audit P1-2 wording); `RequestDownload`'s transaction orchestration is out of audit scope and unchanged. |
| 2026-12-20 (session 4 closeout) | **ERN-4..ERN-10 ALL CLOSED, CI-verified** — commits 4a046d6/8a23eb0/8f93ba3/533252a/de991eb/89bb683/497f365 each green in CI; final run 50633125606: composer.lock-committed install → full migration gate chain → phpunit 929 tests / 3967 assertions on MySQL 8.4 → `if: always()` frontend build. Suite grew 910 → 929 tests. ERN-6 wiring discovery recorded in MEMORY (pre_system never fires on the spark CLI path — guard at both entries). External-review backlog fully executed; remaining open items are owner-side only (WAV-01 execution, EXPLAIN plans, production S3/AV adapters behind the explicit acknowledgment seam, AUTH-002/CAT-009 reviewed gaps). |
| 2026-12-20 (session 5, AUTH-002 batch opened) | AUTH-002 closure batch (the last agent-side TRACEABILITY gap — a MUST requirement): hashed single-use expiring token mechanism (`identity_tokens` table + `IdentityTokenPolicy` + repository seam) for BOTH email verification and password reset; email verification flow (register triggers verification email + GET /auth/verify + authed resend under /account); password-reset delivery + real reset semantics replacing the fictional Shield token APIs (Shield 1.2 has NO generateResetToken/verifyResetToken — vendor-verified this session; the old seam methods were silently-swallowed no-ops); `EmailSenderInterface` promoted to `Common\Contracts` (kernel service `emailSender`, NullEmailSender fallback — mirror of the outbox/audit kernel pattern) so Identity can consume the transport seam without a module→module contract and tests get a clean injectMock seam; user_profiles.email_verified_at column; gate manifest 59→60 tables; test lanes: unit token-policy + feature verification/reset flows. Scope note: login is deliberately NOT gated on verification (PRD-silent; recorded). TTLs (24h verify / 1h reset) are PRD-silent policy constants documented for the owner gate. |
| 2026-12-20 (session 5 closeout) | **AUTH-002 CLOSED and CI-verified** — commits 4a9045f (code) + e9bf841 (interface deletion) both green: runs 50644146228 / 50644221740; final run 944 tests / 4073 assertions on MySQL 8.4 with the full migration gate chain (26 files / 60 tables / 76 FK / 101 unique). The ERN-10 reviewed gap that was a MUST requirement is executed: identity_tokens mechanism + verification/reset flows + kernel emailSender seam. Vendor-verified Shield facts recorded in MEMORY (no reset-token API; findByCredentials is the email lookup; re-hash on entity save). |
| 2026-12-20 (session 6, Phase-6 opener) | CAT-009 closure batch (the last reviewed TRACEABILITY gap — a MAY row, executed as the Phase-6 growth opener): platform-curated public collections (`collections`/`collection_products`, migration 162000; `catalog.collections.manage` permission; 5 transactional audit-recorded curation commands; visible-only public reads with published-only ordered product projections) + transparent related fonts per PRD §16.3 (`RelatedProductReadInterface` + `DatabaseRelatedProductRead` — ONE derived statement over shared category/tag map siblings, published-only enforced in the SQL, shared-signal ranking, bounded 8 as the 8th fixed-budget seam of the public detail page). Scope notes: buyer wishlist-collections stay POST-MVP (PRD §4.2/§6.11 ENG); attach accepts any product status (pre-curation) with exposure enforced read-side. |
| 2026-12-20 (session 6 closeout) | **CAT-009 CLOSED and CI-verified; 59/59 PRD rows test-covered. Phase-6 EXPLAIN evidence lane added and green** — commit e19eb25, CI run 50649791555: 983 tests / 4177 assertions on MySQL 8.4 with the full migration gate chain (28 files / 62 tables / 78 FK / 105 unique). `ExplainPlanTest` (driver-portable index-usage assertions over the 5 hot catalog statements) found and fixed the map-join scan gap via `AddTaxonomyMapIndexes` (163000 — category_id/tag_id). Gate manifest + MigrationInventoryTest counts bumped (60→62 tables, 26→28 migrations, 19→21 module files). The "EXPLAIN plans" evidence field is now suite-produced for the catalog hot set; remaining open items are owner-side only (WAV-01 execution, Redis cache-aside / load tests / runbooks in future Phase-6 sessions). |
| 2026-12-20 (session 7, Phase-6 batch opened) | PRD §15.2 cache-aside batch: the `Common\Cache\CacheAside` kernel (namespaced+versioned keys, per-seam TTL map, null-never-cached, testing-env bypass — fixtures stage rows directly, so a warm cache would serve stale projections between re-seeds; the bypass is the honest default with opt-in evidence lanes) over the five PRD-named seams (taxonomy/products/collections/creator-stores/settings); invalidation as a write-use-case contract (20 commands bump namespaces after transCommit; 6 documented-NONE commands); never-a-source-of-truth architecture gate over Payment/Order/Delivery/Finance; ADR-0018 (file handler MVP, Redis swap owner-deployed — mirrors the ADR-0007 S3 posture); ops deliverables (5 runbooks + k6 catalog scaffold). Search deliberately NOT cached (§15.3 measured-DB posture); analytics aggregates deliberately NOT cached yet (wildcard recorder write frequency would thrash per-event invalidation — documented future TTL-only policy). |
| 2026-12-20 (session 7 closeout) | **Phase-6 cache-aside CLOSED and CI-verified** — commits f394da4 (test-db hygiene untrack) + 192802d (code+ops batch), CI run 50653611085: 998 tests / 4231 assertions on MySQL 8.4 with the full migration gate chain (28 files / 62 tables / 78 FK / 105 unique) and the vite build. The `CacheAsideInvalidationTest` lane proves the contract end-to-end with the ERN-7 DBQuery instrumentation (second read = ZERO SQL statements; the write command forces recomputation). Remaining Phase-6 registrations: analytics funnel/report (future session), coupon/promotion (owner approval), owner-run load-test execution + backup-restore rehearsal per the new runbooks. |
| 2026-12-21 (session 8, Phase-6 funnel batch opened) | Analytics funnel & report batch (Phase-6 deliverable "Analytics funnel dan report"; PRD §17 Phase 6 / §6.12 ANA): (a) minimum-event coverage completion — grep-verified that 3 of the 14 §6.12 minimum names were never emitted anywhere (`moderation.product_rejected`, `delivery.download_failed`, `catalog.specimen_interacted`): ProductRejected domain event through the DecideProduct REJECTED arm + NAME_MAP rename (mirror of ProductApproved); direct-recorder calls at the RequestDownload denial arms (the wave-6 read-path seam pattern of cart.item_added/product_viewed); public POST specimen-interaction endpoint + CSRF beacon in specimen.js (tokenRandomize=false makes the embedded meta token stable per session). (b) funnel read model — `AnalyticsFunnelReadInterface` + `DatabaseAnalyticsFunnelRead` (one grouped statement per read over `event_name IN (...) AND occurred_at >= ?`) + `AnalyticsFunnelQuery` orchestrating the canonical 6-step volume funnel (product_viewed → cart.item_added → checkout.started → payment.succeeded → order.fulfilled → download_succeeded) with step/overall conversion ratios + day series; admin report page GET /admin/analytics/funnel (ANALYTICS_READ-gated, days param clamped [7,90]). Scope notes: sessionless volume funnel — analytics rows carry actor_id+correlation_id but no session key, so conversions are honest stage-volume ratios, documented as such (no session stitching); CHANGES_REQUESTED decisions stay event-less (PRD has no name for it); funnel stays uncached like the dashboard (wildcard-recorder write frequency would thrash invalidation — the session-7 documented future TTL-only policy); beacon fires at most once per control kind per page view (interaction signal, not keystroke telemetry). No migration (funnel is a projection over analytics_events; specimen endpoint writes analytics rows only). |
