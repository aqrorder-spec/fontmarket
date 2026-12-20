# CONVENTIONS — Code & Repo Standards

## PHP
- `declare(strict_types=1)` in every file; PSR-12; final classes by default; no unused imports.
- Enums string-backed for statuses; transitions validated via `Common\State\TransitionGuard` with explicit allowed-map (PRD §6.3 note: transitions through domain use cases only).
- DTOs: readonly classes with named constructors (`::fromArray`, `::fromRow`).
- Repositories: interfaces in Domain/Contract (or Application/Contract for cross-module); CI4 Model implementations in Infrastructure.
- Models: `$allowedFields` exhaustive; `useSoftDeletes` only where history-safe (never financial/entitlement).
- Controllers: ValidationTrait + rule arrays; then call ONE application service; render ViewModel arrays. No Eloquent-style relation calls in views.
- Money: `Common\Money\Money` int minor units; currency string; never float math.
- Authorization: `Authorizer->requirePermission()` at use-case start; ownership check for every object-scoped resource (IDOR).
- Events: append via `OutboxInterface` inside the same open transaction.
- Logs: `log_message('info', ...)` with correlation id; redact secrets/tokens/keys/presigned URLs.

## Naming
- Tables snake_case plural; PK `id` BIGINT; FK `<singular>_id`; unique slug `slug`; money `amount_minor` + `currency`; timestamps `created_at/updated_at` (DATETIME).
- Migrations: CI4 six-digit runner format `YYYY-MM-DD-HHMMSS_ClassName.php` (PRD §29.1; four-digit `HHMM` prefixes are INVALID and were renamed 2026-12-19). The four-digit suffixes in `docs/PLAN.md` §3 (`0001`, `0100`, `0200`, …) are SCHEDULE ORDER LABELS, not filenames — actual filenames carry the zero-padded six-digit form (e.g. `2026-12-18-020000_CreateCatalogTables.php`).
- Routes: lowercase dashed URIs grouped per module Config/Routes.php (aggregated in app/Config/Routes.php).
- Permissions: `module.resource.action` (e.g. `catalog.products.manage`, `moderation.products.decide`, `finance.payouts.approve`).

## Views (app/Views)
- Layouts: `app/Views/layouts/{public,authed,admin}.php` + partials (`head`, `nav`, `flash`).
- Only ViewModel arrays from controllers; `esc()` on every dynamic output; capability flags (`$can*`) — no permission computation in views (RBAC-REQ-02).
- States rendered: loading/empty/error/success/disabled/permission-denied blocks.
- JS: progressive enhancement only (modal/tabs/specimen controls); no business logic, no dataset filtering, no pricing in JS (FRONTEND-DATA-01/02).

## Tests
- `tests/unit` (pure domain), `tests/integration` (repo/adapter with fakes), `tests/feature` (HTTP via CI4 test client, authz/IDOR), `tests/architecture` (regex boundary checks).
- Test DB lane: SQLite **shared-file** schema (`writable/test-db.sqlite`, `tests` group) — once-migration via the runner (recorded in `db_migrations`) + FK-safe per-test ROW cleanup in `tearDown` (`Table::truncateMaster`); never `regress(0)`/global schema wipes (CI audit wave-2 roots). `tests/_support` doubles run on the same shared DB.
- Class suffix `Test`; one behavior per test method with `_covers_RequirementID` naming in docblock.

## Git / PR
- Branches `feature/<module>`, `docs/*`; commits conventional (`feat(catalog): …`, `docs(plan): …`), English.
- PR body: requirement IDs, files added, migration impact, security impact, tests authored, evidence note (current tier: CI-passed; owner verification pending WAV-01).
- Never commit: `vendor/`, `node_modules/`, `writable/`, `.env`, `public/build/`.

## composer.lock policy (DECIDED 2026-12-20, ADR-0017 — external-review item ERN-9)
- `composer.lock` IS COMMITTED: the offline-lane lock (PHP 8.4 platform, `codeigniter4/framework` 4.7.7,
  Shield/Queue/Tasks/Settings pinned, phpunit 10.5.x) is the authoritative resolution — CI and deployments
  install the exact locked set, so results are byte-reproducible from the repo.
- Dependency updates require a deliberate `composer update` + lock-refresh commit (visible in review).
- A PHP version bump (`^8.4` today) also requires refreshing the lock.
- `vendor/` stays untracked; the lock is the only reproducibility artifact.

## Pre-push checklist (CI-audit-derived static sweeps)
1. Workflow YAML parses (no unquoted colons in step names).
2. Config drift: custom `app/Config/*` keeps every stock property read at boot (e.g. `Cache::$cacheQueryString`).
3. Model property redeclarations match parent type annotations (`protected array $casts`).
4. Interface signatures: no param narrowing vs framework interfaces (`?array` vs untyped `FilterInterface`).
5. Test doubles implement the full interface method set (Clock::nowString et al.).
6. No `fn (): void => expr` arrow-closures (implicit return vs void); no `*/` inside docblock text.
7. Helper existence: `db()`/`forge()` are project shims, not CI4 core (core provides `db_connect()`).
8. Migration filenames six-digit `HHMMSS` (PRD §29.1); classmap autoloads timestamped classes.
9. File MODES normalized before staging (sandbox mounts 755; repo records 644 except `spark` 100755) — verify `git status --short` shows ONLY the intended file list.
10. Local offline suite green (`writable/test-db.sqlite` wiped for cold-run faithfulness) before any push.
