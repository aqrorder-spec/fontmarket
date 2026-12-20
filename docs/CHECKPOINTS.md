# CHECKPOINTS — Status per PRD §19.1

> Rule: a checkpoint is `DONE` only with passing test evidence. Evidence tiers: authored → local-passed → **CI-passed** → owner-verified.
> 2026-12-20 upgrade: the full suite ran GREEN on GitHub Actions (runs 50519341693 / 50519740494 — 897 tests, 0E/0F/0R, MySQL 8.4 migration gate, npm build) → every checkpoint below holds the **CI-GREEN** tier. `DONE` additionally requires owner-side execution (README Quick Start) plus the performance evidence fields below (EXPLAIN plans — currently open, see docs/ROADMAP.md "External-review backlog").
>
> 2026-12-20 ERN P0 batch: **ERN-1 (AssetQuery N+1 → batch reads) CLOSED with regression test** (AssetQueryBatchReadsTest: 1 latest-read + 1 count-read + zero per-row reads at page sizes 1/10/50/max); **ERN-2 (ActorContext ≤1 build/request) CLOSED** (ActorContextSingleBuildTest); **ERN-3 (migration inventory validator + clean-DB gate) CLOSED** (spark migrations:gate + CI steps + MigrationInventoryTest) — suite grows to 910 tests, CI-green incl. the gate chain on run 50527186404 (main @ 9eb61f9).
>
> 2026-12-20 ERN P1/P2 batch (session 4): **ERN-4..ERN-10 ALL CLOSED, every commit's CI run green** (commits 4a046d6..497f365; final run 50633125606: 929 tests / 3967 assertions on MySQL 8.4). The render-path counters (ERN-7) and the catalog detail query budget (ERN-4) are now suite-produced evidence fields; EXPLAIN plans remain the owner-side field. Production posture is now fail-closed (ERN-6 guard).
>
> 2026-12-20 CAT-009 Phase-6 opener batch (session 6): **CAT-009 CLOSED — the final reviewed gap; 59/59 PRD rows now test-covered.** Curated public collections (`collections`/`collection_products` under `catalog.collections.manage`, visible-only + published-only public reads) + transparent derived related fonts (one bounded statement, published-only — the CAT-009 acceptance locked by RelatedProductsReadTest/CollectionsPageTest); Phase-6 EXPLAIN evidence lane green (ExplainPlanTest + the map indexes it justified — the previously "open owner-side EXPLAIN field" is now suite-produced). Suite grows to 983 tests / 4177 assertions (CI run 50649791555 on MySQL 8.4, gate manifest 62 tables / 78 FK / 105 unique).
> 2026-12-20 AUTH-002 closure batch (session 5): **AUTH-002 (verifikasi email + reset password — a MUST requirement and the last agent-side TRACEABILITY gap) CLOSED** — hashed single-use expiring tokens (`identity_tokens`, 60-table manifest), email verification end-to-end (register → link → verify → resend supersede), password-reset delivery + real token semantics over Shield (`findByCredentials`/re-hash on save), `EmailSenderInterface` promoted to the shared kernel; suite grows to 944 tests / 4072 assertions (local) — CP-2 Identity now carries the AUTH-002 evidence (tests `IdentityTokenPolicyTest`, `EmailVerificationFlowTest`, `ResetPasswordFlowTest`).
>
> Full authoring complete 2026-12-18 (waves 1–6); CI green 2026-12-20 (wave-3 push); owner verification protocol = README Quick Start.

| Checkpoint | Req IDs | Implementation | Migrations/Seeds | Tests authored | Status |
|---|---|---|---|---|---|
| CP-0 Foundation docs | — | docs set complete | — | — | CI-GREEN |
| CP-1 Platform skeleton | AUTH-003/004 | app skeleton, kernel, config | — | architecture tests authored | CI-GREEN |
| CP-2 Identity | AUTH-001..006, CRT-004 (isolation part) | Shield glue, profiles, audit writer | user_profiles, audit_logs | unit+feature | CI-GREEN |
| CP-3 Creator | CRT-001..005 | application/store/payout flows | creator tables | unit+feature | CI-GREEN |
| CP-4 Catalog | CAT-001..009 | products, families, taxonomy, moderation | catalog tables | unit+feature | CI-GREEN |
| CP-5 Asset | STR-001..007 | storage adapters, upload lifecycle, scan | asset tables | unit+integration | CI-GREEN |
| CP-6 Search | SRC-001..005 | DB search + indexing port | — (FULLTEXT index in catalog migration) | unit+integration | CI-GREEN |
| CP-7 Cart | CHK-001..006 | cart lifecycle + server pricing | carts, cart_items | unit+feature | CI-GREEN |
| CP-8 Checkout | CHK-002..005, PAY-001 | sessions, idempotency, snapshot order initiation | checkout_sessions | unit+feature | CI-GREEN |
| CP-9 Order | PAY-001 (snapshot), §6.6 states | orders, items snapshot, histories | orders tables | unit+feature | CI-GREEN |
| CP-10 Payment | PAY-002..007 | gateway adapters, webhook verify/idempotency | payment tables | unit+integration+feature | CI-GREEN |
| CP-11 License | LIC-001..006 | templates, snapshots, entitlements | license tables | unit+feature | CI-GREEN |
| CP-12 Delivery | STR-008/009 | grants, limits, audit, streaming | delivery tables | unit+feature | CI-GREEN |
| CP-13 Finance | FIN-001..006 | ledger, commission, statements, payouts | finance tables | unit+integration | CI-GREEN |
| CP-14 Notification | NOT (all) | outbox owner, templates, queue dispatch | notification tables | unit+integration | CI-GREEN |
| CP-15 Analytics | ANA (all) | events, recorder, admin aggregates | analytics_events | unit | CI-GREEN |
| CP-16 Admin | ADM/SET | moderation queue, users, orders monitor, audit viewer | — | feature | CI-GREEN |
| CP-17 Settings | SET | typed settings + audit on change | settings (package) | unit+integration | CI-GREEN |
| CP-18 Integration | — | route aggregation, seeds, `asset:process-queue` command, checkout order FK migration, analytics read-path wiring, Promotion/Engagement stubs, final docs | RolePermissionSeeder + TaxonomyDemoSeeder | E2E scripts authored | CI-GREEN |

Evidence fields required for `DONE` (owner): test run output, migration OK log, N+1 regression evidence (asset listing + catalog detail budget + render-path counters now produced by the suite itself — AssetQueryBatchReadsTest / PublicCatalogDetailBudgetTest / RenderPathZeroCallsTest), EXPLAIN plans for listed critical queries — now SUITE-PRODUCED for the catalog hot set (`ExplainPlanTest` asserts index usage on both drivers); order list + dashboard aggregates remain owner-run (`EXPLAIN` at the owner gate).

**Session-7 note (2026-12-20, Phase-6 cache-aside batch):** the PRD §15.2 phase deliverable is closed at the CI tier (run 50653611085: 998/4231 on MySQL 8.4) — cache-aside with per-write-use-case invalidation over the five PRD-named seams, guarded against source-of-truth abuse. The PRD §19 owner evidence fields gain suite/authoring support this session: the "backup restore test" now has the gate-verified restore procedure runbook; "load testing" has the k6 scaffold + acceptance gates (execution remains owner-run, evidence recorded per the runbook); the scheduler deliverable has its cron wiring runbook over the shipped spark commands.

**Session-8 note (2026-12-21, Phase-6 analytics funnel & report batch):** the final Phase-6 agent-side deliverable is closed — suite 1013/1013 (4368 assertions local). Two halves: (a) §6.12 minimum-event coverage completion (grep-verified 3 of 14 names were never emitted: moderation.product_rejected → ProductRejected domain event; delivery.download_failed → direct recorder at every RequestDownload denial arm; catalog.specimen_interacted → public POST beacon + specimen.js fire-once-per-kind) with the `MinimumEventCoverageTest` emission gate; (b) the funnel report (6-step sessionless volume funnel + engagement ratio + daily series, GET /admin/analytics/funnel, days clamped [7,90]). CP-15 Analytics carries the ANA-004 evidence including the funnel lanes. CI evidence recorded in `docs/PROGRESS.md`.
