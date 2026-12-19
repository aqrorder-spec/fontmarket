# CodeIgniter 4 Official Documentation Map — FontMarket

**Source:** https://codeigniter.com/user_guide/index.html  
**Scope:** Map the official CodeIgniter 4 User Guide into FontMarket's CI4 modular-monolith architecture. This is documentation analysis, not a claim that the FontMarket repository or CI4 runtime was inspected.

## 1. Documentation information architecture

| Guide section | Topics | FontMarket relevance |
|---|---|---|
| Getting Started | Requirements, Composer installation, running app, worker mode, troubleshooting, deployment, upgrades | Runtime baseline, environment and deployment |
| Guides | First application, REST API tutorial | MVC, routes, request/response fundamentals |
| Overview & General Topics | Application structure, MVC, autoloading, services, factories, HTTP requests, security, configuration, logging, errors, caching, AJAX, modules, environments | Application foundation |
| Request Handling | Routing, controllers, filters, HTTP messages, request classes, RESTful resources | HTTP boundary, authentication and request policy |
| Building Responses | Views, renderer, layouts, View Cells, responses, API resources, CSP, localization | SSR admin/storefront and API responses |
| Handling Databases | Connections, queries, Query Builder, transactions, Models, Entities, Forge, migrations, seeds | Persistence, read models and schema lifecycle |
| Libraries & Helpers | Cache, CORS, CURL, email, files, image, pagination, security, sessions, throttling, uploads, validation | Infrastructure adapters and cross-cutting concerns |
| Advanced Topics | Testing, DB tests, controller/HTTP/CLI tests, mocking, benchmarking, debugging, Spark commands | CI quality gates and maintenance |
| Official Packages | Framework-maintained packages | Optional extensions; verify versions independently |

## 2. Framework capability vs project policy

CodeIgniter provides framework primitives. It does **not** automatically provide FontMarket's DDD boundaries, CQRS read models, RBAC policy model, storage lifecycle, payment ledger, or marketplace business invariants. Those remain application-owned architecture.

## 3. Mapping: official docs to FontMarket

### 3.1 Foundation and modules

| Official page | CI4 capability | FontMarket use | Project rule |
|---|---|---|---|
| [Application Structure](https://codeigniter.com/user_guide/concepts/structure.html) | `app`, `public`, `writable`, `tests`, `vendor/system` | CI4 host application and centralized views | Keep framework code in `vendor`; never patch `system`; web root is `public/` |
| [Autoloading](https://codeigniter.com/user_guide/concepts/autoloader.html) | PSR-4 | `Modules\\Catalog`, `Modules\\Order`, etc. | Register every module namespace and test discovery |
| [Services](https://codeigniter.com/user_guide/concepts/services.html) | Shared service construction | Framework/infrastructure integrations | Domain code receives explicit dependencies; avoid hidden global lookups |
| [Factories](https://codeigniter.com/user_guide/concepts/factories.html) | Framework object factories | CI-managed framework objects | Do not confuse CI factories with domain factories |
| [Code Modules](https://codeigniter.com/user_guide/general/modules.html) | PSR-4 modules and auto-discovery | Modular monolith | Module discovery is not DDD enforcement; dependency rules need architecture tests |
| [Configuration](https://codeigniter.com/user_guide/general/configuration.html) | Config classes and environment config | DB, cache, storage, payment config | Secrets stay outside source control |

### 3.2 HTTP and presentation

| Official page | CI4 capability | FontMarket use | Project rule |
|---|---|---|---|
| [URI Routing](https://codeigniter.com/user_guide/incoming/routing.html) | Explicit route definitions | Storefront/Admin/Creator/Customer routes | Disable legacy auto-routing; declare route groups explicitly |
| [Controllers](https://codeigniter.com/user_guide/incoming/controllers.html) | HTTP controllers | Thin adapters | Controllers call use cases/query services; no SQL, S3 SDK or payment workflow |
| [Controller Filters](https://codeigniter.com/user_guide/incoming/filters.html) | Before/after filters | Authentication, CSRF, throttling, request context | Filters establish request boundary; resource authorization belongs at application boundary |
| [Request Class](https://codeigniter.com/user_guide/incoming/request.html) | Request abstraction | Input parsing and normalized DTO | Validate and normalize before application service |
| [Views](https://codeigniter.com/user_guide/outgoing/views.html) | PHP templates | Centralized `app/Views` | Render supplied ViewModels only |
| [View Layouts](https://codeigniter.com/user_guide/outgoing/view_layouts.html) | Layout/section composition | Separate Admin and Storefront layouts | No DB query, storage call, or repeated permission lookup in layouts/partials |
| [View Cells](https://codeigniter.com/user_guide/outgoing/view_cells.html) | Class-backed view fragments | Optional isolated display fragments | Not a hidden query/application-service layer; enforce query budget |
| [HTTP Responses](https://codeigniter.com/user_guide/outgoing/response.html) | Response construction | HTML, redirect, download and errors | Consistent status and privacy-safe errors |
| [API Responses](https://codeigniter.com/user_guide/outgoing/api_responses.html) | API response helpers/resources | AJAX and integrations | Explicit response DTOs; expose only authorized fields |
| [CSP](https://codeigniter.com/user_guide/outgoing/content_security_policy.html) | Content Security Policy | Browser security | Define policy and test nonce behavior |

### 3.3 Database and migration mapping

| Official page | CI4 capability | FontMarket use | Project rule |
|---|---|---|---|
| [Database Configuration](https://codeigniter.com/user_guide/database/configuration.html) | Database groups | `default`, `tests`, optional reporting group | Test DB isolated from dev/production |
| [Running Queries](https://codeigniter.com/user_guide/database/queries.html) | SQL execution | Repository/query adapters | Parameterize values; never concatenate untrusted input |
| [Query Builder](https://codeigniter.com/user_guide/database/query_builder.html) | Query composition | Persistence adapters/read projections | Explicit projections, bounded queries, allowlisted sort/filter |
| [Transactions](https://codeigniter.com/user_guide/database/transactions.html) | DB transaction APIs | Order/payment/ledger consistency | Keep transactions short; no remote payment/S3 calls inside DB transaction |
| [Models](https://codeigniter.com/user_guide/models/model.html) | Table-oriented CRUD convenience | Optional persistence adapter | CI Model is not the domain model or aggregate root |
| [Entities](https://codeigniter.com/user_guide/models/entities.html) | Entity data objects | Persistence representation where useful | Do not leak persistence entities into Views/API |
| [Database Forge](https://codeigniter.com/user_guide/dbmgmt/forge.html) | Schema manipulation | Migration implementation | Prefer versioned migrations |
| [Database Migrations](https://codeigniter.com/user_guide/dbmgmt/migration.html) | Versioned schema changes | Module migrations | Framework-compatible timestamp names; verify namespace discovery |
| [Database Seeding](https://codeigniter.com/user_guide/dbmgmt/seeds.html) | Seed data | Reference data and fixtures | Separate stable reference seeds from scenario fixtures |

#### Migration naming — official rule

The official migration guide specifies a timestamp prefix, underscore, and descriptive name. Example:

```text
2024-09-08-013653_AddBlogTable.php
```

Timestamp format: `YYYY-MM-DD-HHIISS` — six digits for hour, minute, second. Documented default `timestampFormat`: `Y-m-d-His_`.

Valid FontMarket examples:

```text
2026-12-19-115800_CreateFontsTable.php
2026-12-19-115801_AddFontStatusToFonts.php
```

The four-digit `HHMM` form is invalid for this convention.

#### Module migration discovery

The Code Modules guide states that migrations are discovered within defined PSR-4 namespaces. The migration guide documents `php spark migrate --all` for all namespaces.

Required FontMarket checks:

1. Register each module PSR-4 namespace.
2. Place migration files under that namespace's `Database/Migrations`.
3. Verify with `php spark migrate:status`.
4. Use `php spark migrate --all` when the test scope intentionally includes every registered namespace.
5. Assert expected tables and migration history; do not infer success from process exit alone.
6. Never rename an already-applied migration identity in shared/production without a reconciliation plan.

References:
- [Code Modules](https://codeigniter.com/user_guide/general/modules.html)
- [Database Migrations](https://codeigniter.com/user_guide/dbmgmt/migration.html)

### 3.4 Libraries and cross-cutting capabilities

| CI4 library/topic | FontMarket use | Project boundary |
|---|---|---|
| Cache | Cache read models/settings/catalog fragments | Explicit key ownership, TTL, invalidation, tenant scope |
| CORS | API origin policy | Allowlist origins; no wildcard with credentials |
| CURLRequest | External HTTP | Wrap in adapter; timeout/retry; never call from View |
| Email | Transactional email | Queue delivery |
| Files / Uploaded Files | Upload intake | Validate size, MIME/content and extension; do not trust client filename |
| Image Manipulation | Preview derivatives | Async processing; persist derivative metadata |
| Pagination | Listing pages | Server-side pagination and bounded page size |
| Session | Web session | Authentication/session lifecycle |
| Throttler | Login/API/download limits | Separate policy per route/use case |
| Validation | Request validation | Add domain invariant validation |
| Security | Security primitives | Define project policy and key management |

Library index: https://codeigniter.com/user_guide/libraries/index.html

### 3.5 Testing, debugging and CLI

| Official page | FontMarket use | Required gate |
|---|---|---|
| [Testing](https://codeigniter.com/user_guide/testing/index.html) | CIUnit/PHPUnit foundation | Unit, integration, feature and regression suites |
| [Database Testing](https://codeigniter.com/user_guide/testing/database.html) | `DatabaseTestTrait`, test DB, migrations/seeds | Disposable DB and explicit namespace scope |
| [Controller Testing](https://codeigniter.com/user_guide/testing/controllers.html) | Controller behavior | Status, headers, body and authorization |
| [HTTP Testing](https://codeigniter.com/user_guide/testing/feature.html) | Full request flow | Filters, routes, session, CSRF and response |
| [CLI Testing](https://codeigniter.com/user_guide/testing/cli.html) | Spark command tests | Custom commands and migration validator |
| [Mocking](https://codeigniter.com/user_guide/testing/mocking.html) | External adapter tests | Mock payment, email, storage at boundaries |
| [Benchmarking](https://codeigniter.com/user_guide/testing/benchmark.html) | Performance baseline | Query count, DB time, payload and p50/p95 |
| [Spark Commands](https://codeigniter.com/user_guide/cli/spark_commands.html) | Migrate/seed/maintenance | Safe environment checks and destructive defaults |

#### Clean database gate

```text
Create isolated disposable test database
  -> Assert schema is clean
  -> Validate migration filename inventory
  -> Verify registered PSR-4 namespaces
  -> Run php spark migrate:status
  -> Run php spark migrate --all
  -> Assert expected schema/indexes/constraints
  -> Assert migration history
  -> Run php spark migrate:status again
  -> Assert no pending migrations
  -> Run full test suite
  -> Archive logs and report
  -> Destroy disposable database
```

CI database tests use `DatabaseTestTrait`. The official guide documents `$namespace = null` as the setting to run migrations from all available namespaces. Use deliberately; the default test namespace does not automatically prove every application module was migrated.

## 4. Mapping to FontMarket bounded contexts

| FontMarket context | CI4 integration points | Main concerns |
|---|---|---|
| Identity & Access | Routes, Filters, Sessions, Validation | Authentication, ActorContext, RBAC, object-level authorization |
| Catalog / Product | Routes, Controllers, Query services, Views | Font metadata, category, status, search/listing |
| Asset / Storage | Uploaded Files, Filesystem, adapters, queue/CLI | Private originals, public derivatives, async scan/transform, signed downloads |
| Creator / Vendor | Routes, Filters, Query services, Views | Ownership scope, creator dashboard, moderation |
| Cart & Checkout | Controllers, Transactions, Validation, Session | Server-side pricing and checkout invariants |
| Orders | Query/Command services, Transactions | Order lifecycle and immutable snapshots |
| Payments | HTTP adapter, Transactions, Queue/CLI | Webhooks, idempotency, reconciliation |
| License & Entitlement | Application policies and Query services | License snapshot and access enforcement |
| Downloads | Filters, Throttler, download response, storage adapter | Entitlement, grant, expiry, audit |
| Payout & Ledger | Transactions, queue/CLI, Query services | Immutable financial records and payout authorization |
| Marketing / Email | Email, queue/CLI, templates | Async delivery and campaign tracking |
| Admin / Reporting | Views, Query services, Cache, Benchmarking | Bounded aggregate queries, capability flags, no N+1 |
| Audit / Observability | Logging, Events, CLI, Testing | Correlation ID, actor/action/outcome, retention |

## 5. Request lifecycle mapping

```text
HTTP Request
  -> Explicit Route
  -> Authentication / CSRF / Throttle Filters
  -> Request Context (ActorContext, correlation ID)
  -> Thin Controller
  -> Application Query or Command
      -> Authorization / Policy
      -> Domain rules
      -> Repository / Port
          -> CI4 Database / Query Builder
          -> Storage / Payment / Email adapters only when required
  -> Explicit DTO / ViewModel
  -> CI4 Response / View Renderer
```

Render path must remain side-effect-free:

```text
Controller -> Query Service -> ViewModel -> View/Layout
```

Views, layouts, partials and components must not perform hidden DB queries, permission lookups, S3 calls, remote HTTP calls or business mutations.

## 6. Mapping to existing PRD guardrails

| PRD concern | CI4 docs | Implementation check |
|---|---|---|
| Server-side filter/sort/pagination | Query Builder, Models, Pagination | Browser sends criteria; server validates and queries |
| N+1 prevention | Query Builder, DB Testing, Benchmarking | Query count bounded as row count grows |
| Side-effect-free Views | Views, Layouts, View Cells | Render supplied ViewModel only |
| Storage isolation | Uploaded Files, Working with Files, CURLRequest | Storage adapter from use case/job, never GET render |
| Request-scoped RBAC | Filters, Sessions, Services | Actor context once; authorization at application boundary |
| Module boundaries | Code Modules, Autoloading, Services | PSR-4 discovery plus explicit dependency contracts |
| Migration naming/discovery | Database Migrations, Code Modules | Six-digit time segment, namespace registration, status check |
| Clean test DB | Database Testing, CLI Testing | Disposable DB and migration gate before suite |
| API response contracts | REST resources, API Responses | Explicit response DTO; no ORM leakage |
| Security headers | Security Guidelines, CSP, Filters, Throttler | Explicit policy and automated tests |

## 7. Suggested repository mapping

```text
app/
  Config/
    Autoload.php
    Modules.php
    Routes.php
    Filters.php
    Database.php
  Filters/
    AuthenticationFilter.php
    RequestContextFilter.php
    CsrfPolicyFilter.php
    ThrottlePolicyFilter.php
  Views/
    admin/
      layouts/
      sections/
      components/
      overlays/
      banners/
      pages/
    storefront/
      layouts/
      sections/
      components/
      overlays/
      banners/
      pages/
    shared/

modules/
  Identity/
    Config/
    Controllers/
    Domain/
    Application/
      Commands/
      Queries/
      DTO/
      Contracts/
    Infrastructure/
      Persistence/
      Security/
    Database/
      Migrations/
      Seeds/
    Tests/
  Catalog/
    Config/
    Controllers/
    Domain/
    Application/
    Infrastructure/
    Database/
      Migrations/
      Seeds/
    Tests/
  Order/
    Config/
    Controllers/
    Domain/
    Application/
    Infrastructure/
    Database/
      Migrations/
      Seeds/
    Tests/
  Asset/
    Config/
    Controllers/
    Domain/
    Application/
    Infrastructure/
      Storage/
      Scanning/
      Transformation/
    Database/
      Migrations/
      Seeds/
    Tests/

tests/
  unit/
  integration/
  feature/
  architecture/
  _support/
```

This is a proposed project layout, not a default CI4 skeleton. Register module PSR-4 roots with exact casing and verify discovery configuration. Keep Views centralized as specified by FontMarket's architecture.

## 8. Implementation priority

| Priority | Work item | Evidence |
|---|---|---|
| P0 | Lock CI4 version and compare docs to `composer.lock` | Framework baseline |
| P0 | Fix migration naming and module discovery | Inventory + `migrate:status` |
| P0 | Add disposable clean DB gate | Schema built from zero |
| P0 | Explicit route/filter policy | Route map + auth/CSRF tests |
| P1 | Application query/command boundaries | Module contracts + thin controller tests |
| P1 | Query budgets and N+1 regression tests | Query count at multiple page sizes |
| P1 | Side-effect-free rendering | View/render tests |
| P1 | Storage port and async pipeline | Adapter tests; no storage call on GET |
| P1 | ActorContext and capability ViewModel | Permission lookup count + IDOR tests |
| P2 | API response contracts and CSP | Contract and security-header tests |
| P2 | Observability/performance baseline | p50/p95, slow query, correlation IDs |

## 9. Version verification checklist

- [ ] Record exact `codeigniter4/framework` version from `composer.lock`.
- [ ] Verify each linked page against that version.
- [ ] Check version-specific notes and deprecations.
- [ ] Confirm module namespaces in `app/Config/Autoload.php`.
- [ ] Confirm auto-discovery settings in `app/Config/Modules.php`.
- [ ] Confirm migration timestamp format and parser behavior for the locked version.
- [ ] Run `php spark migrate:status` on clean test DB.
- [ ] Run `php spark migrate --all` and assert module schema.
- [ ] Run full suite only after migration gate passes.

## 10. Official source index

- [User Guide Index](https://codeigniter.com/user_guide/index.html)
- [Application Structure](https://codeigniter.com/user_guide/concepts/structure.html)
- [Code Modules](https://codeigniter.com/user_guide/general/modules.html)
- [URI Routing](https://codeigniter.com/user_guide/incoming/routing.html)
- [Controller Filters](https://codeigniter.com/user_guide/incoming/filters.html)
- [Views](https://codeigniter.com/user_guide/outgoing/views.html)
- [View Layouts](https://codeigniter.com/user_guide/outgoing/view_layouts.html)
- [View Cells](https://codeigniter.com/user_guide/outgoing/view_cells.html)
- [Query Builder](https://codeigniter.com/user_guide/database/query_builder.html)
- [Models](https://codeigniter.com/user_guide/models/model.html)
- [Entities](https://codeigniter.com/user_guide/models/entities.html)
- [Database Migrations](https://codeigniter.com/user_guide/dbmgmt/migration.html)
- [Database Seeding](https://codeigniter.com/user_guide/dbmgmt/seeds.html)
- [Testing](https://codeigniter.com/user_guide/testing/index.html)
- [Testing Your Database](https://codeigniter.com/user_guide/testing/database.html)
- [Spark Commands](https://codeigniter.com/user_guide/cli/spark_commands.html)
- [Security Guidelines](https://codeigniter.com/user_guide/concepts/security.html)

## 11. Evidence and coverage boundary

- This map is based on the public official User Guide index and official pages linked above.
- It maps framework documentation to FontMarket; it does not prove the project currently implements these patterns.
- No local FontMarket repository, installed framework source, binary, runtime process, or test suite was inspected.
- REA analysis tools were not available in the active tool inventory; no REA session or target analysis is claimed.
- Confirm behavior against the exact framework version pinned in `composer.lock`.
