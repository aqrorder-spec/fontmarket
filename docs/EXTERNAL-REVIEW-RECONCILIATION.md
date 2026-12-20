# EXTERNAL-REVIEW-RECONCILIATION — External Audit Findings vs Current Main

> Reconciliation date: 2026-12-20.
> External sources (archived verbatim under `docs/external/`):
> 1. `docs/external/GITHUB-PRD-CODE-COMPARISON.md` — repo inspection at commit `3aaa521` (2026-12-19), CI run #26 (`50449749519`).
> 2. `docs/external/CODEIGNITER4-DOCS-MAP-FONTMARKET.md` — CI4 official User-Guide map into FontMarket policy.
>
> Reconciled against: `main @ 03f368d` (2026-12-20) — CI runs `50519341693` (ceebfb6) and `50519740494` (03f368d) both **`success`**: composer install → ADR-0014 gate → `migrate --all` (7 vendor + 17 module migrations on MySQL 8.4) → phpunit **897/897 green** → npm build.
>
> **Key timing fact:** the comparison document inspected `3aaa521`, the last commit BEFORE the wave-3 remediation batch landed (`e128154..03f368d`, 2026-12-20). Its "current blocker" (86E/51F/4R phpunit) was closed by that batch. Findings below are triaged against the post-wave-3 tree.

## 1. Triage of GITHUB-PRD-CODE-COMPARISON.md findings

| ID | Finding (as inspected at 3aaa521) | Current state @ 03f368d | Verdict |
|---|---|---|---|
| P0-1 | CI red: 86 errors / 51 failures / 4 risky; frontend build skipped | Wave-3 batch landed (65 files, 5 commits). CI runs 50519341693 + 50519740494: `success`, 897 tests, 0 errors / 0 failures / 0 risky, build executed | **RESOLVED** (audit trail: docs/MEMORY.md waves 1–3) |
| P0-2 | `ActorContextFilter::before()` builds context and DISCARDS it; consumers may rebuild; request-scoped sharing not guaranteed | Filter rebinds both seams per request; ERN batch 2026-12-20 adds the recommended factory-invocation-counter test (`ActorContextSingleBuildTest`: exactly 1 build per request incl. authenticated pages; sharing smoke included) | **RESOLVED** (ERN-2 CLOSED 2026-12-20) |
| P0-3 | `AssetQuery` per-row version reads: `findLatestByAssetId()` + `listByAssetId()` per asset (N+1) | ERN batch 2026-12-20: `findLatestByAssetIds`/`countByAssetIds` batch reads (single statement each) wired into `listByOwner()`/`recentVersionsByOwner()`; regression gate `AssetQueryBatchReadsTest` proves 1+1 batch reads and zero per-row reads at page sizes 1/10/50/max | **RESOLVED** (ERN-1 CLOSED) |
| P0-4 | Migration filename repair present; add permanent inventory validator + clean-DB gate | ERN batch 2026-12-20: `Common\Migrations\MigrationInventory` validator (runner-faithful discovery; filename/class/FQCN/duplicate checks) + `spark migrations:gate inventory\|pre\|post` + CI steps (clean-DB pre-check, post-migrate manifest/FK/unique/history==inventory assertions, `migrate:status` no-pending grep, evidence artifacts) + phpunit-lane `MigrationInventoryTest` | **RESOLVED** (ERN-3 CLOSED) |
| P1-1 | `PublicCatalogQuery` fans out `LicenseOptionQueryInterface->find()` per license option | ERN-4 batch 2026-12-20: seam gained `findMany()` (one statement for the whole id set; absent ids omitted; empty set performs no read); `PublicCatalogQuery` resolves template names in ONE batched read; regression gate `PublicCatalogDetailBudgetTest` (counting spies on the license/options/styles seams) proves 1 batched read + 0 `find()` fan-out + constant per-seam read counts at 1/2/4/8 options × 1/3/6 styles, plus the zero-options no-read case | **RESOLVED** (ERN-4 CLOSED 2026-12-20) |
| P1-2 | `AnalyticsDashboardQuery` uses `db()->query()` directly in the Application layer; limit has no maximum | ERN-5 batch 2026-12-20: aggregates sunk to `AnalyticsAggregateReadInterface` + `DatabaseAnalyticsAggregateRead`; the same closure applied to `UsersMonitorQuery` (`UsersMonitorReadInterface` + `DatabaseUsersMonitorRead`, SQL out of the Application query); `topActors` limit validated into [1, MAX_TOP_ACTOR_LIMIT=100]; architecture gate `NoRawDbCallsInApplicationQueriesTest` scans every `modules/*/Application/Queries` class for raw DB tokens (Application Commands may still orchestrate transactions — scope note in the SDD ledger) | **RESOLVED** (ERN-5 CLOSED 2026-12-20) |
| P1-3 | Production storage adapter + malware scanner not proven operational (Local + Noop defaults) | ERN-6 batch 2026-12-20: `Common\Boot\ProductionPostureGuard` asserts at BOTH entry points (web `pre_system` + the `spark` CLI entry — CI 4.7's `pre_system` never fires on the spark path): under production, Local storage + Noop scanner REFUSE to boot unless the owner acknowledges the deferral via `FONTMARKET_ACK_UNSAFE_POSTURE=1` (acknowledged deferral logs loudly, never silent); proven fail-closed locally; quarantine lifecycle already test-enforced (asset never ready before scan). The actual S3 adapter + real AV engine remain owner-deployed at the ADR-0007/STR-006 seams — the deferral is now explicit, not silent | **RESOLVED as fail-closed guard** (ERN-6 CLOSED 2026-12-20; production adapters remain owner-deployed) |
| P1-4 | Test DB hygiene: shared persistent schema + row cleanup; CI clean-state not asserted; README wording ambiguous | Wave 2/3 established: shared-file SQLite (tests group), once-migration via runner, FK-safe row cleanup in tearDown, no `regress(0)` batch wipes. README CI description corrected in the docs batch. ERN batch 2026-12-20 closes the rest: CI now runs the explicit clean-DB pre-check + post-migrate schema/history assertions (`migrations:gate pre`/`post`) | **RESOLVED** (ERN-3 CLOSED 2026-12-20) |
| P1-5 | `NoSideEffectsInViewTest` static token scan incomplete (no runtime instrumentation) | ERN-7 batch 2026-12-20: runtime lane `RenderPathZeroCallsTest` (feature) — DBQuery-event listener counts every SQL statement per request on catalog listing / product detail / search results; the ERN-2 ActorContextFactory counter proves exactly 1 RBAC build per request; `CountingStorageAdapter` spy bound at the Asset seam proves ZERO storage calls; statement count asserted CONSTANT across 1/10/max seeded rows (a per-row query in fetch+render would scale) | **RESOLVED** (ERN-7 CLOSED 2026-12-20) |
| P1-6 | Frontend build skipped when phpunit fails (same job) | ERN-8 batch 2026-12-20: the frontend build step carries `if: always()` — Vite build + npm evidence are produced even when phpunit fails; overall failure semantics preserved (a failed test step still fails the job; a failed build fails it too) | **RESOLVED** (ERN-8 CLOSED 2026-12-20) |
| P2-1 | PRD version drift: repo header says v2.0, README points to v2.1, external working PRD at v2.2 | This batch: `docs/PRD-v2.2.md` imported as authoritative (header corrected to Version 2.2), v2.1 archived at `docs/history/PRD-v2.1.md`, README + PLAN pointers updated. v2.2 delta vs v2.1 = changelog row + §29 (migration naming/discovery/clean-DB gate) ONLY — all § references in older docs remain valid in v2.2 | **RESOLVED (this batch)** |
| P2-2 | Root `composer.lock` absent; exact locked versions unverifiable | ERN-9 batch 2026-12-20: **ADR-0017 ACCEPTED — `composer.lock` COMMITTED** (framework 4.7.7, Shield/Queue/Tasks/Settings, phpunit 10.5.67); CI installs the exact locked set; trade-offs documented (deliberate lock-refresh commits, PHP-bump refresh); CONVENTIONS + .gitignore policy updated | **RESOLVED** (ERN-9 CLOSED 2026-12-20) |
| P2-3 | PLAN.md four-digit migration labels vs six-digit filenames confusion | This batch: CONVENTIONS + PLAN §3 now carry an explicit note — the four-digit suffixes in PLAN §3 are SCHEDULE ORDER LABELS; actual filenames are six-digit `HHMMSS` (e.g. `2026-12-18-020000_CreateCatalogTables.php`) | **RESOLVED (this batch)** |
| §4 clusters | Named test-failure clusters (Cart purge, Catalog slug index, Taxonomy, Order idempotency, Search ordering, Notification timestamps, Checkout output-buffer, Payment risky) | These were precisely the wave-3 tail; suite now 897/897 green — root causes recorded in docs/MEMORY.md (session 2026-12-19, resume 10) | **RESOLVED** |

Cross-cutting P2 recommendation adopted: **evidence tiers** — authored → local-passed → CI-passed → owner-verified. README banner + CHECKPOINTS statuses now use the CI-passed tier; `DONE` still requires owner execution plus the performance evidence fields — the N+1 regression evidence for the asset listing (ERN-1), the catalog detail budget (ERN-4) and the render-path counters (ERN-7) are now produced by the suite itself; EXPLAIN plans remain the open owner-side field.

## 2. CI4 docs map — required checks vs implementation

| Required check (from CODEIGNITER4-DOCS-MAP-FONTMARKET.md) | Status @ 03f368d |
|---|---|
| Six-digit `HHMMSS` migration filenames; four-digit form banned | DONE (2026-12-19 rename; PRD §29.1 imported; CONVENTIONS rule) |
| Every module PSR-4 namespace registered (Autoload) | DONE — 16 module namespaces |
| `php spark migrate --all` covers all registered namespaces | DONE — 7 vendor + 17 module migrations apply on CI MySQL 8.4 |
| `migrate:status` pending-none assertion in CI | DONE 2026-12-20 (ERN-3: gate post history==inventory + explicit `migrate:status` no-pending step) |
| Clean disposable DB gate with pre/post schema assertions | DONE 2026-12-20 (ERN-3: `migrations:gate pre` clean assertion + `post` 59-table manifest / FK≥70 / unique≥40 / history==inventory) |
| Explicit routes only; auto-routing disabled | DONE (PRD §9.4; setAutoRoute(false)) |
| Centralized `app/Views`; layouts/partials render supplied ViewModels only | DONE (ADR-0013 + static guard); runtime instrumentation DONE 2026-12-20 (ERN-7 `RenderPathZeroCallsTest`) |
| Unit/integration/feature/architecture suites | DONE — all four lanes authored AND CI-executed green |
| Verify docs against the composer.lock-locked version | DONE 2026-12-20 (ERN-9/ADR-0017: lock committed; CI installs the exact locked set) |
| Render path side-effect free (no DB/storage/RBAC calls in views) | DONE — static guard + runtime proof (ERN-7: DB/storage/RBAC counters at 1/10/max rows on listing/detail/search) |

## 3. Remaining backlog (registered in docs/ROADMAP.md §"External-review backlog")

| ID | Item | Source | Status |
|---|---|---|---|
| ERN-1 | AssetQuery batch version reads (`findLatestByAssetIds`/`countByAssetIds`) + query-count regression tests at 1/10/50/max page sizes | comparison P0-3 | **CLOSED 2026-12-20** (batch methods + `AssetQueryBatchReadsTest`) |
| ERN-2 | ActorContext factory-invocation-counter test (≤1 build per request) | comparison P0-2 | **CLOSED 2026-12-20** (`ActorContextFactory` counter + `ActorContextSingleBuildTest`) |
| ERN-3 | Migration inventory validator + clean-DB gate (`migrate:status` no-pending, schema/history assertions) | comparison P0-4; PRD §29.3 | **CLOSED 2026-12-20** (`MigrationInventory` + `spark migrations:gate` + CI steps + `MigrationInventoryTest`) |
| ERN-4 | PublicCatalog batch license-template read (`findMany`) + fixed detail-page query budget | comparison P1-1 | **CLOSED 2026-12-20** (seam `findMany` + `PublicCatalogDetailBudgetTest`; commit 4a046d6, CI green) |
| ERN-5 | Analytics aggregates moved to Infrastructure read repository; validated limit maximum | comparison P1-2 | **CLOSED 2026-12-20** (aggregate read repository + UsersMonitor closure + limit clamp + architecture guard; commit 8a23eb0, CI green) |
| ERN-6 | Production storage/scanner posture: S3 adapter or explicit deferral; fail-closed scan gate; startup guard against unsafe bindings | comparison P1-3 | **CLOSED 2026-12-20** (fail-closed `ProductionPostureGuard` at web+spark entries, `FONTMARKET_ACK_UNSAFE_POSTURE` acknowledgment seam; commit 8f93ba3, CI green; production adapters stay owner-deployed) |
| ERN-7 | Render-path instrumentation: zero DB/storage/network/RBAC calls at 1/10/max rows | comparison P1-5 | **CLOSED 2026-12-20** (`RenderPathZeroCallsTest` DB/storage/RBAC counters; commit 533252a, CI green) |
| ERN-8 | CI workflow: frontend build `if: always()` or separate job (overall failure semantics preserved) | comparison P1-6 | **CLOSED 2026-12-20** (ci.yml `if: always()`; commit de991eb, CI green) |
| ERN-9 | Decision: commit `composer.lock` for reproducible CI/deployments (trade-off documented) | comparison P2; docs-map checklist | **CLOSED 2026-12-20** (ADR-0017 ACCEPTED, lock committed; commit 89bb683, CI green incl. locked install) |
| ERN-10 | Requirement-ID traceability matrix (ID → path → test → evidence) | comparison P2-1 item 3 | **CLOSED 2026-12-20** (`docs/TRACEABILITY.md`: 59 PRD IDs × paths × tests + reviewed gaps; commit 497f365, CI green — final run 50633125606, 929/3967 on MySQL). Update 2026-12-20 (session 5): the AUTH-002 reviewed gap was subsequently CLOSED (hashed-token mechanism + verification/reset test lanes — see ROADMAP "Post-ERN followup" and docs/PROGRESS.md); CAT-009 remains the single reviewed gap (MAY priority, out of MVP scope) |

## 4. Document pointer rules after this batch

- Authoritative PRD: `docs/PRD-v2.2.md` (Bahasa Indonesia; v2.0 and v2.1 archived under `docs/history/`).
- Pre-2026-12-20 documents (ADRs, MEMORY, PROGRESS, historical PLAN text) that cite `docs/PRD-v2.1.md` or "PRD v2.1" refer to the then-authoritative document, now at `docs/history/PRD-v2.1.md`. They are historical records and are intentionally not rewritten; every § reference they make resolves unchanged in v2.2 (v2.2 = v2.1 + §29).
- External audit evidence is archived under `docs/external/`; this file is the single reconciliation record.
