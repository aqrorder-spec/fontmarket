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
- Migrations: `YYYY-MM-DD-HHMMSS_ClassName.php` (fixed prefixes per docs/PLAN.md §3 to guarantee FK order).
- Routes: lowercase dashed URIs grouped per module Config/Routes.php (aggregated in app/Config/Routes.php).
- Permissions: `module.resource.action` (e.g. `catalog.products.manage`, `moderation.products.decide`, `finance.payouts.approve`).

## Views (app/Views)
- Layouts: `app/Views/layouts/{public,authed,admin}.php` + partials (`head`, `nav`, `flash`).
- Only ViewModel arrays from controllers; `esc()` on every dynamic output; capability flags (`$can*`) — no permission computation in views (RBAC-REQ-02).
- States rendered: loading/empty/error/success/disabled/permission-denied blocks.
- JS: progressive enhancement only (modal/tabs/specimen controls); no business logic, no dataset filtering, no pricing in JS (FRONTEND-DATA-01/02).

## Tests
- `tests/unit` (pure domain), `tests/integration` (repo/adapter with fakes; SQLite in-memory), `tests/feature` (HTTP via CI4 test client, authz/IDOR), `tests/architecture` (regex boundary checks).
- Class suffix `Test`; one behavior per test method with `_covers_RequirementID` naming in docblock.

## Git / PR
- Branches `feature/<module>`, `docs/*`; commits conventional (`feat(catalog): …`, `docs(plan): …`), English.
- PR body: requirement IDs, files added, migration impact, security impact, tests authored, evidence-pending note (WAV-01).
- Never commit: `vendor/`, `node_modules/`, `writable/`, `.env`, `public/build/`.
