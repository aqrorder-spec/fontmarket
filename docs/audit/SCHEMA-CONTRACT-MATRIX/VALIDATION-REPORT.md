# Validation report — Schema Contract Matrix

**Repository:** `https://github.com/aqrorder-spec/fontmarket`  
**Reviewed source commit:** `a9d1743c70967cd065efd258f9cf8f01706ac9d9`  
**Target DB engines:** MySQL 8.4 and MariaDB 11.4  
**Target PHP:** 8.4

## Source inspection

- Git tree at the reviewed commit contains exactly 29 module migration files.
- The migration inventory matches the contract's 29 relative paths.
- Each migration path now has a pinned Git blob SHA-1 fingerprint in the manifest.
- Current repository `.github/workflows/ci.yml` still runs its existing MySQL 8.4 lane; it does not yet contain the dual-engine contract workflow.
- Current `app/Commands/MigrationsGateCommand.php` table inventory predates the four Engagement production tables. `patches/patch-migrations-gate.diff` updates it from 64 to 68 expected production tables and changes the aggregate FK/unique values into safety floors.

## Contract manifest

| Measure | Verified count |
|---|---:|
| Module migration files | 29 |
| Expected production tables | 68 |
| Module-owned tables | 57 |
| Module-defined columns | 539 |
| Primary-key assertions | 57 |
| UNIQUE-index assertions | 49 |
| Required query-index assertions | 47 |
| Foreign-key assertions | 86 |
| Migration source fingerprints | 29 |

## Tests executed in this preparation environment

- `php -l scripts/database/schema-contract.php` — passed.
- `php -l scripts/database/compare-schema-contracts.php` — passed.
- JSON parse and internal manifest count/coverage assertions — passed.
- `--contract <path> --check-only` positive fixture — passed.
- Modified migration source against pinned blob hash negative fixture — failed as expected.
- Schema comparator equivalent-snapshot positive fixture — passed.
- Schema comparator changed-column-type negative fixture — failed as expected.
- GitHub Actions workflow YAML parse — passed.
- `bash -n` for every workflow `run:` block — passed.
- `php tests/run-schema-contract-fixtures.php` — passed as a self-contained regression suite, including separated and equals CLI option forms.

The CLI option parser was corrected to accept both `--output path` and `--output=path`. The previous workflow used the former while the exporter only supported the latter, which would have prevented snapshot creation.

## Not executed

- Live migrations and schema assertions on MySQL 8.4.
- Live migrations and schema assertions on MariaDB 11.4.
- Real cross-engine parity using database-generated snapshots.
- Full PHPUnit suite against MariaDB.

The preparation container has PHP 8.4 but does not have `ext-mysqli`, Docker Engine, MySQL client/server, or MariaDB client/server. Therefore no live DB result is claimed. The new GitHub Actions workflow is prepared but has not been committed or run against the repository.

## Status

**Static preparation: PASS. Live database matrix: NOT RUN.**

Do not mark the database checkpoint complete until both engine jobs and the schema parity job are green and their artifacts are retained.
