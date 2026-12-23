# FontMarket — Automated Schema Contract Matrix

Baseline repository: `aqrorder-spec/fontmarket`  
Baseline commit: `a9d1743c70967cd065efd258f9cf8f01706ac9d9`  
Baseline engines: MySQL `8.4`, MariaDB `11.4`, PHP `8.4`

## What this package adds

- An explicit contract for the 29 module migration files.
- An inventory for 68 expected production tables, 57 module-owned tables and 539 module columns.
- Required assertions for primary keys, unique indexes, query indexes and foreign-key relationships.
- Critical type/nullability/default assertions for selected money, payment, checkout and engagement fields.
- SHA-1 Git blob fingerprints for every reviewed migration file. A changed migration fails before database execution until the contract is deliberately reviewed and regenerated.
- A canonical schema snapshot exporter and a MySQL/MariaDB parity comparator.
- An additive GitHub Actions workflow that runs the migration gates and contract against MySQL 8.4 and MariaDB 11.4, then compares snapshots.

## Apply to the repository

This package is based on the exact repository commit above. From the repository root:

```bash
git rev-parse HEAD
# Expected: a9d1743c70967cd065efd258f9cf8f01706ac9d9

git apply --check patches/patch-migrations-gate.diff
git apply patches/patch-migrations-gate.diff
```

Copy the package contents into the repository root (preserving directory paths). The new workflow is additive: it does not replace `.github/workflows/ci.yml`.

The migration-gate patch is required because the Engagement module added four production tables after the gate's earlier table manifest. It updates the table inventory and changes legacy aggregate constraint floors to safety floors; the detailed per-table rules now live in `schema-contract.json`.

## Run static fixtures (no database required)

Run the portable regression fixtures before applying the package:

```bash
php tests/run-schema-contract-fixtures.php
```

The fixture runner validates PHP syntax, manifest counts, both CLI option forms, migration fingerprint drift failure, and comparator positive/negative behavior. It does not substitute for a real database run.

## Run locally

Requirements: PHP 8.4 with `ext-mysqli`, Composer dependencies installed, and a clean disposable MySQL 8.4 or MariaDB 11.4 database.

First verify that migration inventory and source files still match the reviewed baseline:

```bash
php scripts/database/schema-contract.php --check-only
```

Then migrate a clean database using the project migration gate:

```bash
php spark migrations:gate inventory
php spark migrations:gate pre
php spark migrate --all
php spark migrations:gate post
php spark migrate:status
```

Export a contract snapshot (the CLI accepts both `--output path` and `--output=path`):

```bash
FONTMARKET_DB_HOST=127.0.0.1 \
FONTMARKET_DB_PORT=3306 \
FONTMARKET_DB_NAME=fontmarket_ci \
FONTMARKET_DB_USER=root \
FONTMARKET_DB_PASSWORD=root \
  php scripts/database/schema-contract.php --output build/schema-contract-mysql.json
```

Repeat against MariaDB on its mapped port, then compare:

```bash
php scripts/database/compare-schema-contracts.php \
  build/schema-contract-mysql.json \
  build/schema-contract-mariadb.json
```

Use disposable databases only. The workflow drops and recreates `fontmarket_ci` to normalize its default charset/collation before applying migrations. Never point this workflow at production or a database containing user data.

## Contract semantics

The gate intentionally fails when:

1. A migration file is added, removed, renamed or edited without an explicit contract update.
2. The migrated schema contains a missing or unexpected production table.
3. A module-owned table is missing, or has an added/removed module column not reviewed in the manifest.
4. A repository-critical column, selected critical type/nullability/default rule, primary key, unique index, required query index or foreign key is absent or incompatible.
5. The canonical MySQL and MariaDB snapshots differ in columns, indexes, foreign-key actions or CHECK constraints.

The full snapshot records table/column metadata beyond the selected critical rules. Cross-engine comparison is exact after creating both databases with `utf8mb4_unicode_ci`. If an engine reports a genuine metadata representation difference, do not blindly ignore it: classify whether it changes storage or query semantics, then add a narrowly-scoped normalizer with a test.

## Current known gaps (not silently treated as passes)

These items are recorded in the manifest and printed during schema verification. They remain remediation work, not evidence that the database is safe:

| ID | Severity | Finding |
|---|---:|---|
| `FIN-SCHEMA-001` | P1 | Nullable `ledger_accounts.creator_id` permits multiple NULL values under the current UNIQUE key; platform-account uniqueness per currency is not guaranteed. |
| `FIN-SCHEMA-002` | P1 | `ledger_transactions` business-source idempotency lacks a physical unique source-key constraint. |
| `FIN-SCHEMA-003` | P1 | `payout_transactions.payout_request_id` is indexed but not unique. |
| `PAY-SCHEMA-001` | P2 | Webhook lookup pair `(provider, provider_event_id)` is not protected by the corresponding composite unique constraint. |
| `DB-MIG-001` | P2 | `AddTaxonomyMapIndexes::down()` drops mapping tables instead of only reverse-lookup indexes. |
| `DB-FK-001` | P2 | Nullable `asset_upload_sessions.asset_version_id` has no FK to `asset_versions.id`. |
| `DB-FK-002` | P2 | `creator_applications.decided_by` has no FK to `users.id`. |

P1 items should be addressed before enabling payment/payout concurrency at production scale. Any correction must be delivered as a forward migration with data preflight and rollback/recovery notes; do not rewrite already-applied migrations.

## Baseline counts

| Contract area | Count |
|---|---:|
| Module migrations | 29 |
| Expected production tables | 68 |
| Module-owned tables | 57 |
| Migration-defined module columns | 539 |
| Primary-key assertions | 57 |
| UNIQUE-index assertions | 49 |
| Required query-index assertions | 47 |
| Foreign-key assertions | 86 |

## Important execution limitation

Static preparation and regression tests can run without a database. The live MySQL 8.4 and MariaDB 11.4 matrix must run in GitHub Actions (or on a host with Docker/servers and `ext-mysqli`). A local run is not considered complete until both engine jobs and the parity job are green with uploaded artifacts.
