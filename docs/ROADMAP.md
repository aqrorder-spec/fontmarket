# ROADMAP — Phase Plan (from PRD §19)

| Phase | Scope | Branches | Status |
|---|---|---|---|
| 0 — Product & Architecture Foundation | docs/PRD, REA-MAP, ADR set, permission matrix, conventions, checkpoints | `docs/foundation` | CI-GREEN (WAV-01 owner review pending) |
| 1 — Core Platform Foundation | CI4 skeleton, PSR-4 modules, routes+filters, Shield, RBAC baseline, migration framework, logging/audit baseline | `feature/platform-skeleton`, `feature/identity` | CI-GREEN |
| 2 — Creator & Catalog | creator onboarding/store, taxonomy, product/font model, editor+specimen, moderation, public catalog+search, SEO/sitemap | `feature/creator`, `feature/catalog`, `feature/search` | CI-GREEN |
| 3 — Asset Pipeline & Delivery Foundation | storage adapters, public/private separation, controlled upload, quarantine/scan/checksum/versions, entitlement-aware download | `feature/asset`, `feature/delivery` | CI-GREEN |
| 4 — Commerce & Payment | cart, checkout, order snapshots, sandbox gateway, webhook idempotency, payment history, entitlement issuance, library | `feature/cart`, `feature/checkout`, `feature/order`, `feature/payment`, `feature/license` | CI-GREEN |
| 5 — Finance, Creator Dashboard & Admin | commission snapshot, append-only ledger, statements, payouts, admin tools, refund workflow, audit viewer, settings | `feature/finance`, `feature/notification`, `feature/analytics`, `feature/admin`, `feature/settings` | CI-GREEN |
| 6 — Hardening, Analytics & Growth | performance profiling, Redis cache-aside, search improvements, load tests, runbooks | future session | DEFERRED (ERN backlog registered below feeds this phase) |

Gate evidence per phase: suite is now **CI-passed** (runs 50519341693 / 50519740494, 897/897 green, 2026-12-20); owner-side execution (WAV-01) and performance evidence fields remain pending. Promotion & Engagement modules are post-MVP placeholders only.

## External-review backlog (ERN — registered 2026-12-20)

Source: `docs/EXTERNAL-REVIEW-RECONCILIATION.md` (external audit at commit 3aaa521 reconciled against post-wave-3 main; see also `docs/external/`). These are the accepted open work items, ordered by the external audit's priority:

| ID | Item | Exit condition | Priority |
|---|---|---|---|
| ERN-1 | `AssetQuery` per-row version reads → batch (`findLatestByAssetIds`/`countByAssetIds`) | Query count bounded at 1/10/50/max page sizes | P0 |
| ERN-2 | ActorContext factory-invocation-counter test | ≤1 `ActorContextFactory::build()` per request proven | P0 |
| ERN-3 | Migration inventory validator + clean-DB gate (PRD §29.3): filename/class checks, `migrate:status` no-pending, schema/history assertions | Invalid files fail CI; post-migrate assertions pass | P0 |
| ERN-4 | `PublicCatalogQuery` license-template batch read + fixed detail query budget | Detail-page query count independent of options/styles | P1 |
| ERN-5 | Analytics aggregate SQL → Infrastructure read repository; validated limit max | No `db()` call in Application query class | P1 |
| ERN-6 | Production storage/scanner posture: S3 adapter or explicit deferral; fail-closed scan; startup guard vs unsafe bindings | Unsafe posture cannot ship silently | P1 |
| ERN-7 | Render-path runtime instrumentation (zero DB/storage/RBAC calls at 1/10/max rows) | Zero calls while rendering critical pages | P1 |
| ERN-8 | CI workflow: frontend build `if: always()` or separate job | Build runs even when tests fail; overall failure semantics kept | P1 |
| ERN-9 | Decision: commit `composer.lock` for reproducible builds | Decision recorded with trade-off | P2 |
| ERN-10 | Requirement-ID traceability matrix (ID → path → test → evidence) | Matrix generated and reviewed | P2 |
