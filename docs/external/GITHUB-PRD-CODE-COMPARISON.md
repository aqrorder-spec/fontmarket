# FontMarket — PRD vs GitHub Repository Comparison

**Repository:** https://github.com/aqrorder-spec/fontmarket  
**Branch:** `main`  
**Commit inspected:** `3aaa5214e0594846e57343ccc73b0dc76b559924`  
**Inspection date:** 2026-12-19  
**Declared framework:** `codeigniter4/framework: ^4.7` in `composer.json`. A root `composer.lock` was not found through GitHub Contents API, so the exact locked version could not be confirmed.

> Scope: static inspection of selected repository files, module paths, migration names, CI configuration, query services, authorization and storage adapters, documentation, and the latest GitHub Actions job. No local clone or runtime profiling was performed.

## 1. Executive assessment

The repository has a substantial modular CodeIgniter 4 implementation and already reflects many requirements from the FontMarket PRD and the official CI4 documentation map.

The migration filename/discovery repair is present in `main`. All inspected module migration names use the six-digit `HHMMSS` component, `app/Config/Migrations.php` uses `Y-m-d-His_`, module-specific PSR-4 prefixes are registered, and the latest GitHub Actions migration step passed.

However, the latest CI run is still failing at PHPUnit:

- Workflow run #26, ID `50449749519`
- Commit `3aaa5214e0594846e57343ccc73b0dc76b559924`
- Migration step: success
- PHPUnit: failure
- Result: **897 tests, 2,954 assertions, 86 errors, 51 failures, 4 risky**
- Frontend build: skipped because the test step failed

So the four-digit migration filename issue is no longer the active CI failure on the inspected commit. The current blocker is the remaining test suite and several code-level issues described below.

## 2. Repository/framework mapping snapshot

| Area | Evidence | Assessment |
|---|---|---|
| Framework declaration | `composer.json` | CI4 `^4.7`, PHP `^8.4`; exact lock not confirmed |
| Module namespaces | `app/Config/Autoload.php` | 16 module namespaces explicitly mapped |
| Module discovery | `app/Config/Modules.php` | Composer discovery enabled; route discovery deliberately omitted |
| Routing | `app/Config/Routes.php` | Explicit routes, auto-routing disabled, module route aggregation |
| Migrations | `app/Config/Migrations.php`, module migration paths | Six-digit `HHMMSS` filenames; generator format `Y-m-d-His_` |
| CI | `.github/workflows/ci.yml`, latest run/job | `migrate --all` succeeded; PHPUnit failed |
| Queries | Catalog, Asset, Admin, Analytics query classes | Explicit projections and pagination in several paths; some query fan-out remains |
| RBAC | `ActorContext`, factory, `Authorizer`, filter, Services | Snapshot model exists; singleton/request lifecycle is not reliably enforced |
| Storage | Asset service registry and adapter files | Port/adapter exists; local adapter and Noop scanner are defaults |
| Rendering | centralized `app/Views`, architecture test | Some static guards exist; render-path purity is not comprehensively proven |
| Testing | README, CHECKPOINTS, Actions logs | Checkpoints remain `NEEDS_REVIEW`; latest test run is red |

## 3. Findings and remediation

### P0 — CI remains red after migration repair

**Observed:** The latest run successfully completed `php spark migrate --all`, then failed during PHPUnit. The job log reports 897 tests, 2,954 assertions, 86 errors, 51 failures, and 4 risky tests. Frontend build was skipped.

**Required:**
1. Capture and classify the complete PHPUnit report by common root cause.
2. Fix shared database fixture/reset semantics, deterministic time, repository behavior, and schema/constraint issues before changing isolated assertions.
3. Re-run failing tests individually, then affected module suites, then the complete suite.
4. Preserve migration and test logs as CI artifacts.
5. Run frontend build in a separate job, or with `if: always()`, while retaining an overall failed workflow if backend tests fail.

Evidence:
- https://github.com/aqrorder-spec/fontmarket/actions/runs/50449749519
- https://github.com/aqrorder-spec/fontmarket/actions/runs/50449749519/job/155664925445

### P0 — Migration filename/discovery repair is present; add permanent guard

**Observed:**
- `app/Config/Migrations.php`: `$timestampFormat = 'Y-m-d-His_'`.
- `app/Config/Autoload.php`: per-module PSR-4 prefixes registered.
- Sample module migration files use `YYYY-MM-DD-HHMMSS_...`.
- Latest CI migration step passed.
- Commit history explicitly records renaming 17 migration files from the incompatible four-digit format.

**Assessment:** The original filename pattern issue appears fixed in this commit.

**Required:**
1. Add an automated migration inventory validator for every registered module.
2. Fail CI on invalid names, duplicate version prefixes, missing namespaces or missing expected migration paths.
3. Assert `migrate:status` has no pending migrations after migration.
4. Assert expected module tables, indexes, constraints and migration history rows exist.
5. Do not rename already-applied migration identities in shared/production without a migration-history reconciliation plan.
6. Commit `composer.lock` if reproducible dependency installation is required.

### P0 — ActorContext is not demonstrably resolved once per request

**Observed:**
- `ActorContextFilter::before()` calls `ActorContextFactory::build()` and discards the returned instance.
- `Services::actorContext()` calls `ActorContextFactory::build()` when created through its non-shared path.
- `Services::authorizer()` calls `static::actorContext()` without explicitly requesting the shared instance.

**Impact:** The design intends one ActorContext and permission snapshot per request, but the inspected implementation does not guarantee that consumers reuse the exact instance. Repeated consumers may rebuild it.

**Required:**
1. Store the immutable ActorContext in a request-scoped holder or request attribute.
2. Make `service('actorContext')` return the same instance throughout the request.
3. Make `authorizer` consume that shared context.
4. Add a factory invocation counter test that proves at most one build per request.
5. Reset context between CLI/worker jobs in long-running processes.
6. Add invalidation tests if cross-request permission caching is later introduced.

### P0 — AssetQuery has per-row version repository calls

**Observed:** `modules/Asset/Application/Queries/AssetQuery.php::listByOwner()` loops through assets and calls:
- `findLatestByAssetId()` for each asset
- `listByAssetId()` for each asset to compute `version_count`

`recentVersionsByOwner()` also calls `findLatestByAssetId()` inside an asset loop.

**Impact:** If these repository methods each issue a database query, query count grows linearly with assets. This contradicts the PRD's bounded-query/N+1 requirement.

**Required:**
1. Add batch methods such as `findLatestByAssetIds(array $ids)` and `countByAssetIds(array $ids)`, implemented using grouped queries or database-supported subqueries/window functions.
2. Alternatively, use a single listing read projection joining latest-version data and aggregate counts.
3. Keep version-history reads separate for single-asset detail.
4. Add query-count regression tests at 1, 10, 50 and maximum page-size assets.
5. Prove query count remains bounded as result row count increases.

### P1 — PublicCatalog detail can fan out license template queries

**Observed:** `PublicCatalogQuery::findPublishedBySlug()` loads styles, metadata, license options, categories and tags. While mapping license options, it calls `LicenseOptionQueryInterface::find()` for each option.

**Impact:** Template lookups can become one query per license option if the contract implementation is query-backed.

**Required:**
1. Add a batch `findMany(array $ids)` operation or a joined read projection for license template names.
2. Batch categories and tags where practical.
3. Define a fixed detail-page query budget independent of number of styles/license options.
4. Add query-count and payload regression tests.

### P1 — Analytics query service bypasses the repository boundary

**Observed:** `AnalyticsDashboardQuery` uses the repository for grouped event counts, but uses `db()->query()` directly for daily series and top actors. The `limit` is clamped to a minimum but has no maximum.

**Required:**
1. Move aggregate SQL to an Infrastructure read repository/read model.
2. Set a validated maximum for the limit.
3. Check indexes for event name/date and actor aggregation.
4. Add EXPLAIN and query-budget evidence.

### P1 — Production storage adapter and malware scanner are not proven operational

**Observed:**
- Asset service registry binds `StorageAdapterInterface` to `LocalFilesystemAdapter`.
- Scanner default is `NoopAssetScanner`.
- The storage folder contains `S3PresignedAdapterInterface` and `S3SigV4UnavailableAdapter`; a concrete production S3 implementation was not established by inspected files.
- Local adapter is documented as a development posture under `writable/`.

**Impact:** A storage interface is not proof of a working production S3 adapter. A no-op scanner must not silently satisfy the production asset safety gate.

**Required:**
1. Implement and test a concrete S3-compatible adapter, or explicitly defer S3 production use.
2. Add a production startup/deployment guard that refuses unsafe LocalFilesystem/NoopScanner bindings unless explicitly overridden and documented.
3. Make unscanned/unvalidated assets ineligible for publication and download.
4. Ensure Storage SDK/network calls occur only in upload/download use cases or workers, never during page rendering.
5. Instrument storage calls and assert zero calls during dashboard/list/detail rendering.
6. Fail closed when malware scan is unavailable or fails.

### P1 — Test database hygiene requires explicit clean-state enforcement

**Observed:**
- Test DB group points to `writable/test-db.sqlite`, a file path.
- CI runner is fresh per run, but the workflow does not explicitly assert that the schema is clean before migration.
- Recent local remediation uses a shared persistent schema and row cleanup because `CIUnitTestCase` migration refresh behavior had cleared shared schema between tests.
- README says CI mirrors SQLite configuration; workflow includes a MySQL service. The exact active group/configuration should be made unambiguous.

**Required:**
1. Delete/recreate the SQLite file at job start, or use a unique temporary DB path per job.
2. Assert no application tables remain before migration bootstrap.
3. Clarify whether the migration gate is MySQL or SQLite; production DB is declared MySQL 8.4. Prefer a MySQL integration gate as authoritative.
4. Assert migration inventory and schema after migration.
5. Prohibit global `regress(0)`/global down operations from clearing a shared schema across tests.
6. Isolate tests with transactions or FK-safe row cleanup and explicit ownership.

### P1 — View side-effect architecture test is useful but incomplete

**Observed:** `tests/architecture/NoSideEffectsInViewTest.php` scans `app/Views` for selected forbidden tokens and scans for `->can()` / `hasPermission()`.

**Limitations:** Token scanning can miss wrapper services, aliases, helper indirection, custom View Cells, constructor I/O, lazy ORM traversal, and indirect calls.

**Required:**
1. Keep static checks and add integration render tests instrumenting DB, Storage, network and authorization adapters.
2. Render critical list pages at 1, 10 and max rows; assert no per-row dependency calls.
3. Restrict components to ViewModel/props-only contracts.
4. Add architecture rules that block View imports of repositories, storage adapters, database services and authorization services.

### P1 — Frontend verification is skipped when PHPUnit fails

**Observed:** Frontend build follows PHPUnit in the same job. In run #26, it was skipped.

**Required:** Put frontend build in a separate job or use `if: always()` so it runs independently. The workflow must still fail overall when either required job fails.

### P2 — PRD/version source-of-truth drift

**Observed:**
- README points to `docs/PRD-v2.1.md` as authoritative.
- The repository PRD file header identifies version 2.0.
- The external working PRD has since advanced to v2.2 with migration and clean-database guardrails.
- `docs/CONVENTIONS.md` documents the actual six-digit filename pattern, while `docs/PLAN.md` has shortened four-digit migration order labels (these appear to be schedule labels, not actual filenames; make that distinction explicit).
- A root `composer.lock` was not found.

**Required:**
1. Update repository PRD to v2.2, or explicitly define the repository's PRD version and maintain a delta map from external v2.2.
2. Align README, PRD header, roadmap, checkpoints and conventions on one source of truth.
3. Add PRD-to-code traceability: requirement ID → implementing path → test → evidence.
4. Commit `composer.lock` for reproducible CI/deployments.
5. Distinguish test authored, local run passed, CI passed and owner verified.

## 4. Test-log clusters visible in the latest run

Examples from the accessible tail of the latest PHPUnit log:

- Cart repository tests: deletion/purge, batch-limit and idempotency expectations fail.
- Catalog migration test: duplicate product slug unique-index expectation fails.
- Taxonomy repository test: category/tag kind resolution expectation fails.
- Order repository test: idempotency unique-key test errors.
- Search fake-adapter tests: deterministic ordering/tie-break and filter result order mismatch.
- Notification outbox tests: fixed expected timestamp differs from wall-clock time; malformed payload/JSON exception expectation not met.
- Checkout access tests: risky output-buffer cleanup warnings.
- Payment migration test: risky test path with no assertion.

These are examples, not a complete grouping of all 86 errors. Retrieve the complete report and group common root causes before changing assertions.

## 5. PRD traceability snapshot

| PRD area | Repository alignment | Remaining gap |
|---|---|---|
| Modular monolith / DDD | Good structural alignment | Enforce dependency boundaries, not only folders/namespaces |
| CQRS/read services | Present | Batch query gaps and direct DB access in Analytics application layer |
| Server-side pagination/filter | Present in key list paths | Verify all endpoints and cap page sizes |
| N+1 prevention | Partial | AssetQuery batch redesign; PublicCatalog license template batch lookup |
| Side-effect-free Views | Static guard exists | Runtime instrumentation and broader dependency boundary tests |
| Storage isolation | Interface and local adapter exist | Production S3 and malware scan operation not proven |
| Request-scoped RBAC | ActorContext and Authorizer exist | Context result discarded by filter; rebuild possible |
| Migration naming/discovery | Repaired on inspected main | Permanent inventory/clean DB guard needed |
| Clean DB / test lifecycle | Workarounds and CI steps exist | Explicit clean-state contract needed |
| Engineering evidence | README and checkpoints describe it | Current CI is failing; no DONE claim justified |

## 6. Recommended priority order

| Priority | Work item | Exit condition |
|---|---|---|
| P0-1 | Triage latest 86 errors / 51 failures / 4 risky | Root-cause groups and affected tests pass |
| P0-2 | Fix ActorContext request-scope sharing | One context resolution per request proven |
| P0-3 | Remove AssetQuery per-row version reads | Query count bounded for all page sizes |
| P0-4 | Migration inventory + clean DB gate | All registered migrations discovered; schema assertions pass |
| P1-1 | Batch PublicCatalog license/taxonomy reads | Product detail query budget fixed |
| P1-2 | Move Analytics aggregate SQL to Infrastructure | No direct database call in Application query class |
| P1-3 | Production Storage/scanner gate | Concrete adapter and fail-closed scanning policy |
| P1-4 | Strengthen render-path tests | Zero DB/Storage/network/RBAC calls while rendering |
| P1-5 | Independent frontend CI job | Frontend build runs even when backend tests fail |
| P2-1 | Align PRD and repo docs | One authoritative version and traceability matrix |

## 7. Important repository links

- Repository: https://github.com/aqrorder-spec/fontmarket
- Latest CI run #26: https://github.com/aqrorder-spec/fontmarket/actions/runs/50449749519
- Latest CI job: https://github.com/aqrorder-spec/fontmarket/actions/runs/50449749519/job/155664925445
- Autoload config: https://github.com/aqrorder-spec/fontmarket/blob/main/app/Config/Autoload.php
- Migrations config: https://github.com/aqrorder-spec/fontmarket/blob/main/app/Config/Migrations.php
- CI workflow: https://github.com/aqrorder-spec/fontmarket/blob/main/.github/workflows/ci.yml
- Asset query: https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Asset/Application/Queries/AssetQuery.php
- ActorContext filter: https://github.com/aqrorder-spec/fontmarket/blob/main/app/Common/Filter/ActorContextFilter.php
- Public catalog query: https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Catalog/Application/Queries/PublicCatalogQuery.php
- Analytics dashboard query: https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Analytics/Application/Queries/AnalyticsDashboardQuery.php
- View architecture test: https://github.com/aqrorder-spec/fontmarket/blob/main/tests/architecture/NoSideEffectsInViewTest.php

## 8. Limitations

- Inspected through GitHub connector read operations on `main`, not a local clone.
- Root `composer.lock` was not found, so exact resolved framework/package versions remain unverified.
- No local `php spark`, PHPUnit, frontend build, EXPLAIN, query profiler or runtime request instrumentation was run.
- Latest Actions workflow result and job log were read from GitHub. The connector-provided log excerpt is truncated to its tail; full classification of all test failures is incomplete.
- No repository files were modified, no commit was created and no pull request was opened.
