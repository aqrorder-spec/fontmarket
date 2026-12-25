# Validation report — Schema Contract Matrix

**Repository:** `https://github.com/aqrorder-spec/fontmarket`
**Current reviewed source commit:** `e070b7f2fdfcc9fbe0525ebaf1674c9fae3cd2e0` (FIN-CP02 audit lineage; the manifest itself is sourced at `b1d223235ff0fd394b3501d7e306a20e0f3b0f3a` and no migration file changed between `b1d2232` and the audit HEADs — verified by `git diff --name-only 649adc5..HEAD | grep Migrations` = 0 files)
**Target DB engines:** MySQL 8.4 and MariaDB 11.4
**Target PHP:** 8.4
**Report version:** 2.0 (regenerated 2026-12-25 by FIN-CP02 §5.3 — supersedes the `a9d1743c`-era v1 numbers: 29 migrations / 57 tables / 539 columns / 49 unique / 86 FK. Those numbers described the tree BEFORE the Engagement tables, the financial idempotency anchors, the refund namespacing/recovery metadata, and the redaction migrations landed; they were stale and are not copied forward.)

## Source inspection (current tree, verified 2026-12-25)

- Git tree at `e070b7f` contains exactly **38 module migration files** (`modules/*/Database/Migrations`; there is no `app/Database/Migrations` production path).
- The migration inventory validator (`php spark migrations:gate inventory`) passes on the same set: six-digit runner-format filenames, namespace/class/file consistency, zero duplicate versions or classes.
- Every migration path carries a pinned Git blob SHA-1 fingerprint in the manifest (**38 fingerprints**, `migration_blob_sha1`), keyed from the manifest's source commit `b1d2232`; the fingerprint set is unchanged through the audit HEADs.
- `app/Commands/MigrationsGateCommand.php` currently codes an expected-table manifest of **72 tables**, a foreign-key floor of **72** and a unique-index floor of **40** (comment text in the file still says "71 tables" / "70 foreign keys" — cosmetic doc drift recorded as FIN-CP02 F11; the coded values are authoritative and green in CI).

## Contract manifest (scripts/database/schema-contract.json, contract_version 4)

| Measure | Verified count |
|---|---:|
| Module migration files | 38 |
| Migration source fingerprints (blob SHA-1) | 38 |
| Expected production tables | 72 |
| Module-owned tables | 61 |
| Module-defined columns | 596 |
| Primary-key assertions | 61 |
| UNIQUE-index assertions | 58 |
| Required query-index assertions | 50 |
| Foreign-key assertions | 97 |
| Required-column tables / rules | 61 / 10 |
| Known gaps | none (`known_gaps: []`) |

## Live database matrix (GitHub Actions, dual engine + parity)

- **FIN-CP02 re-run on the current audit HEAD — run `51784007481` on `e070b7f` (dispatched 2026-12-25): ALL THREE JOBS `success`:**
  - Contract on PHP 8.4 / **MySQL 8.4** — success.
  - Contract on PHP 8.4 / **MariaDB 11.4** — success.
  - **MySQL 8.4 vs MariaDB 11.4 parity** — success.
  - https://github.com/aqrorder-spec/fontmarket/actions/runs/51784007481
- Prior matrix green in the same manifest era: run `51638148794` on `9f149a1` (the redaction-migration batch C head), which resynced the fixtures expectations to the 38-fingerprint contract (36→38 files, 71→72 tables, 574→596 columns) after the matrix run `51636874668` correctly failed closed on the inventory drift.
- The matrix workflow is path-filtered (migrations / repositories / queries / gate command / `scripts/database/**`); the FIN-CP02 audit batches (docs + tests only) touch none of those paths, so the `e070b7f` run above IS the current-HEAD schema verification demanded by the checkpoint: the migration set is byte-identical from `649adc5` through the audit HEADs.

## Migration rollback discipline (checked, not executed against production)

All 38 migrations carry a `down()`; the financial set (Finance 4 + Payment 7 + Promotion 1 + Order 2 + Checkout 3) was reviewed line-by-line in FIN-CP02 Task 4: forward-only data preflights fail loudly on pre-existing duplicates; the idempotency-anchor migration's `down()` restores the legacy plain keys and drops the anchor columns; the taxonomy rollback fix (ADR-0028 D7) drops only the indexes it created. Down/re-up cycles on a disposable database are exercised by the matrix lanes and the contract fixtures; no production rollback is performed or claimed.

## Status

**Live database matrix: PASS (MySQL 8.4 + MariaDB 11.4 + parity) at the current audit HEAD.** The v1 preparation-era "NOT RUN" status is superseded: the dual-engine workflow is committed, path-gated, and green (latest: run `51784007481` on `e070b7f`, 2026-12-25, dispatched by FIN-CP02).
