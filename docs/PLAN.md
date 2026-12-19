# PLAN — Implementation Plan (task-by-task)

> Superpowers pipeline deliverable. Execution model adapted per client instruction: tests are **authored, not executed**; each task ends with a branch push + PR (merged in order), not a green-test gate. Task granularity: one module = one branch = one PR.

## 0. Branch/PR sequence (progress log)

| Step | Branch | Contents | PR |
|---|---|---|---|
| 0 | `main` | README, .gitignore, .editorconfig, .gitattributes, docs/PRD-v2.1.md, docs/history/PRD-v2.0.md | initial commit |
| 1 | `docs/foundation` | REA-MAP, SPEC, PLAN, SDD_LEDGER, ARCHITECTURE, ROADMAP, CHECKPOINTS, MEMORY, PROGRESS, CONVENTIONS, permission-matrix, ADR-0001..0014 | #1 |
| 2 | `feature/platform-skeleton` | CI4 4.7.7 appstarter baseline (real stock skeleton from client-uploaded reference zip) + shared kernel + tooling | composer.json, package.json, vite.config.js, env.example, phpunit.xml, spark, preload.php, public/*, app/** (stock configs + custom), resources/**, .github/workflows/ci.yml, tests/** (stock probes + kernel tests) | #2 |
| 3 | `feature/identity` | Identity module + user_profiles migration + audit writes | #3 |
| 4 | `feature/creator` | Creator module | #4 |
| 5 | `feature/license` | License module (templates + product options + snapshots/entitlements) | #5 |
| 6 | `feature/catalog` | Catalog module (largest) | #6 |
| 7 | `feature/asset` | Asset module + storage adapters | #7 |
| 8 | `feature/search` | Search module | #8 |
| 9 | `feature/cart` | Cart module | #9 |
| 10 | `feature/order` | Order module | #10 |
| 11 | `feature/checkout` | Checkout module | #11 |
| 12 | `feature/payment` | Payment module | #12 |
| 13 | `feature/delivery` | Delivery module | #13 |
| 14 | `feature/finance` | Finance module | #14 |
| 15 | `feature/notification` | Notification module (outbox owner) | #15 |
| 16 | `feature/analytics` | Analytics module | #16 |
| 17 | `feature/admin` | Admin module (audit owner) | #17 |
| 18 | `feature/settings` | Settings module | #18 |
| 19 | `feature/integration` | Route aggregation final, seeds, Promotion/Engagement stubs, README final, CHECKPOINTS/PROGRESS final | #19 |

Each module branch also updates `docs/PROGRESS.md` (+ `docs/CHECKPOINTS.md`, `docs/MEMORY.md` at milestones). Merge order (License before Catalog for the product-license-options FK; Order before Checkout for the PlaceOrder contract).

## 1. Shared kernel contract (authored once in step 2, used by all modules)

- `Common\Authorization\ActorContext` + `ActorContextFactory` + `Authorizer` + `Permissions` registry (request-scoped; RBAC-REQ-01).
- `Common\Contracts\{OutboxInterface, AuditWriterInterface}` cross-module seams + `NullOutbox`/`NullAuditWriter` fallbacks (ADR-0011/ADR-0012; real implementations land with Notification/Admin).
- `Common\Events\DomainEvent` base, `EventDispatcher` (module subscriptions registered in `Config\Services::registerModules()` at pre_system).
- `Common\Money\Money` (integer minor units + currency).
- `Common\Time\Clock` / `SystemClock`.
- `Common\State\TransitionGuard` + `InvalidTransitionException`.
- `Common\Identity\OpaqueId` (server-generated object keys / public refs).
- `Common\Pagination\{PageRequest, PageResult}` (bounded page size, sort allowlist carrier).
- `Common\Http\ErrorResponse` (PRD §11.3 error contract).
- `Common\Log\CorrelationId` (per request/job).

## 2. Per-module task template (repeated 16×)

1. Domain: entities, enums + transitions (TransitionGuard), VOs, exceptions, repository/contract interfaces, domain events, domain policies.
2. Application: command handlers (authorize → validate state → persist → outbox event), query services (explicit projections, batch reads, pagination), DTOs.
3. Infrastructure: CI4 models (allowed fields, casts), repository implementations, adapters (storage/payment/etc.), outbox/audit integration.
4. Presentation: controllers (validate input via ValidationTrait, call use case, render ViewModel), routes file, CSRF posture.
5. Database: migrations (Forge; utf8mb4; FK + indexes per REA-MAP §10) + seeds (non-business data only).
6. Tests: unit (state machines, invariants, money math, idempotency keys), integration (repo + migration + adapter fakes), feature (authorization, IDOR isolation, visibility rules), architecture (boundary/purity regex checks).
7. Views (app/Views/<area>): ViewModel-only data; loading/empty/error states; no queries in views (PRD §27.3).
8. Docs update: PROGRESS entry with requirement IDs + files; CHECKPOINTS status NEEDS_REVIEW; MEMORY deltas.

## 3. Migration order (FK dependency-safe; fixed filename timestamps run in this order during `migrate --all`)

> NOTE (2026-12-20): the four-digit suffixes below (`0001`, `0100`, `0200`, …) are SCHEDULE ORDER LABELS from the authoring plan — not migration filenames. Actual filenames use the CI4 six-digit `HHMMSS` runner format per PRD §29.1 (e.g. `2026-12-18-020000_CreateCatalogTables.php`, `2026-12-18-050000_CreateCartTables.php`); the four-digit-to-six-digit rename happened in the 2026-12-19 CI audit and is CI-proven by `migrate --all`.

1. 2026-12-18-0001 Identity: user_profiles (users tables come from Shield's own migrations).
2. 2026-12-18-0100 Creator: creator_applications, creator_profiles, creator_stores, creator_payout_profiles.
3. 2026-12-18-0140 License (part 1): license_templates.
4. 2026-12-18-0200 Catalog: categories, tags, font_families, font_styles, font_metadata, products, product_versions, product maps (+FULLTEXT, MySQL only).
5. 2026-12-18-0220 License (part 2): product_license_options (FK → products, license_templates).
6. 2026-12-18-0300 Asset: assets, asset_versions, asset_upload_sessions, asset_scan_results, product_assets (FK → products, assets, asset_versions).
7. 2026-12-18-0500 Cart: carts, cart_items.
8. 2026-12-18-0600 Checkout: checkout_sessions.
9. 2026-12-18-0700 Order: orders, order_items, order_status_histories.
10. 2026-12-18-0800 Payment: payment_attempts, payment_transactions, payment_webhook_events, refunds.
11. 2026-12-18-0900 License (part 3): license_snapshots, entitlements (after orders).
12. 2026-12-18-1000 Delivery: download_grants, download_events.
13. 2026-12-18-1100 Finance: ledger_*, commission_rules, creator_statements, payout_*.
14. 2026-12-18-1200 Notification: outbox_events, notification_templates, notification_attempts.
15. 2026-12-18-1300 Analytics: analytics_events.
16. Settings: via codeigniter4/settings package migration (vendor namespace).
17. 2026-12-18-1500 Admin: audit_logs.

Note: files exist only after their module's branch merges; a full `php spark migrate --all` is expected after the complete checkout (README §Quick start).

## 4. Verification protocol (owner environment — README documented)

```
composer install
php spark migrate --all
php spark db:seed App
php vendor/bin/phpunit
npm install && npm run build
php spark serve
```

CI (`.github/workflows/ci.yml`) mirrors: install → migrate (SQLite test config) → phpunit.

## 5. Superpowers adaptations (recorded)

- TDD loop reduced to "author test + implementation together" (client waived execution).
- Subagent review loop replaced by orchestrator-led consistency review per module (interface fit, namespace fit, guardrail compliance) before each PR.
- Finishing branch: PR + merge per client instruction; PR body carries requirement IDs, migration impact, security impact (PRD README rule #6).
