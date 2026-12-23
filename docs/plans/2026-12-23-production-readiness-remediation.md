# Production-Readiness Remediation Plan (audit a9d1743c) — 2026-12-23

> Superpowers pipeline deliverable (brainstorm/REA → this plan → TDD batches → review → push-per-batch).
> Input: `prompt_audit_repositori_production_readiness.md` (user audit, target `main @ a9d1743c`) +
> `fontmarket-schema-contract-matrix` package (schema-contract tooling + `patches/patch-migrations-gate.diff`).
> REA verification: every Wave-1/2 finding below was re-confirmed against source before planning (see
> `docs/audit/PRODUCTION-READINESS-REMEDIATION.md` for the per-finding ledger).

## Execution model (this session)

- TDD is executable locally: static PHP 8.4.13 CLI (`/home/z/php/bulk/php`) with intl/mysqli/sqlite3
  runs the full `Tests` + `Security` suites on the SQLite lane (CI parity: same suites run on
  Actions MySQL 8.4). MysqlConcurrency stays CI-only (no local MySQL server).
- Push policy (client rule #5): push to `main` with PAT when a BATCH completes and the local suite
  is green; monitor the Actions run to completion before starting the next batch.
- Each batch = logical commits + docs ledger updates (SDD_LEDGER rows, PROGRESS row, MEMORY delta).

## Batch 1 — Wave 1 (P0 blockers + CI release gate) + contract-matrix package

| # | Task | Files | Test |
|---|------|-------|------|
| 1.1 | `ProductionPostureGuard`: payment posture section — provider resolves to `fake` under `production` = **non-acknowledgable** violation (money-critical: the ACK env covers storage/scanner deferrals only, never payment). | `app/Common/Boot/ProductionPostureGuard.php` | unit: fake provider + production + ACK=1 → still throws; storage/scanner violations remain acknowledgable |
| 1.2 | `PaymentRules::provider()`: empty/absent `payment.provider` under `production` → fail-closed (loud `RuntimeException`) instead of the `fake` default; non-production keeps the deterministic `fake` default (dev/testing lanes unchanged). | `modules/Payment/Config/PaymentRules.php` | unit: production+empty → exception; testing+empty → `fake` |
| 1.3 | `FakePaymentGateway::secret()`: unset `payment.fakeWebhookSecret` under production → throw (the `dev-secret` default exists ONLY outside production; defense-in-depth behind the boot guard). | `modules/Payment/Infrastructure/Adapters/FakePaymentGateway.php` | unit: production+unset → exception; testing+unset → `dev-secret` |
| 1.4 | Route gating: `webhooks/fake` sandbox group registered ONLY when environment != production. | `modules/Payment/Config/Routes.php` | feature: production route collection → 404 on sandbox routes; testing → routes exist |
| 1.5 | CI-GATE-001a: `set -o pipefail` in every piped `run:` of `.github/workflows/ci.yml` (gate inventory/pre, migrate --all, gate post, migrate:status). | `.github/workflows/ci.yml` | workflow lint (`bash -n` per block) — same discipline as the contract-matrix fixtures |
| 1.6 | CI-GATE-001b: apply `patches/patch-migrations-gate.diff` — EXPECTED_TABLES 64→68 (+reviews/wishlists/wishlist_items/review_reports), floors documented as safety floors. | `app/Commands/MigrationsGateCommand.php` | existing gate post-lane + new table count assertion stays structural |
| 1.7 | Apply the schema-contract-matrix package: `scripts/database/{schema-contract.php, schema-contract.json, compare-schema-contracts.php}`, `tests/run-schema-contract-fixtures.php`, additive `.github/workflows/schema-contract-matrix.yml`; docs (README/VALIDATION-REPORT) into `docs/audit/SCHEMA-CONTRACT-MATRIX/`. | new files | `php tests/run-schema-contract-fixtures.php` green locally; `php scripts/database/schema-contract.php --check-only` green against pinned baseline |
| 1.8 | CI-001 partial: commit `package-lock.json` (lockfileVersion 3, vite 6 pins) + `.nvmrc` (node 22) so the frontend lane is reproducible. | new files | `npm ci && npm run build` locally |

Push batch 1 → CI (main suite + new schema-contract-matrix workflow against MySQL/MariaDB) must be green.

## Batch 2 — Wave 2 (schema constraints & validation) — forward migrations + preflight, never rewriting applied schema

| # | Task | Files | Test |
|---|------|-------|------|
| 2.1 | FIN-SCHEMA-001: `ledger_accounts.account_key` VARCHAR(64) NOT NULL DEFAULT '' → backfill (`platform:{currency}` / `creator:{id}:{currency}`) → UNIQUE `account_key`; repository writes the key; entity carries it. Duplicate-platform-row preflight fails the migration by design. | new migration + `DatabaseLedgerAccountRepository`, `LedgerAccount` | integration: unique rejects 2nd platform row per currency; unit: key derivation |
| 2.2 | FIN-SCHEMA-002: `ledger_transactions.source_key` VARCHAR(96) NULL → backfill per kind (`order_settlement:{order_id}`, `refund_adjustment:{refund_ref}`, `payout:{payout_ref}`; reversal anchors its business source the same way; manual `adjustment` rows stay NULL) → UNIQUE nullable source_key. Repository computes the key on insert; duplicate-key → re-read existing row (idempotent). | new migration + `DatabaseLedgerTransactionRepository`, `LedgerTransaction` | integration: second settlement for same order rejected physically; unit: source-key derivation incl. null for adjustment |
| 2.3 | FIN-SCHEMA-003: `payout_transactions` UNIQUE on `payout_request_id` (explicit name, driver-aware create-first/drop-plain-key per the settlement-invariants pattern). Preflight duplicates fail by design. | new migration | integration: double payout-txn insert rejected |
| 2.4 | DB-PAY-001: `payment_webhook_events` UNIQUE → composite `(provider, provider_event_id)` (drop legacy single-column unique driver-aware); `payment_transactions` gains `provider` VARCHAR(50) NOT NULL DEFAULT '' backfilled from `payment_attempts.provider` via join, then UNIQUE `(provider, provider_txn_id)` replaces the single-column unique. Entities/repos/models carry `provider`. | new migration + `PaymentTransaction`, `DatabasePaymentTransactionRepository` (+ settlement writer populates provider) | integration: same provider_txn_id under different providers coexists; same under one provider rejected |
| 2.5 | DB-MIG-001: `AddTaxonomyMapIndexes::down()` drops ONLY the two indexes it created (driver-aware), never the mapping tables. Deliberate contract fingerprint regen accompanies it (documented in the ledger; up()-schema is byte-identical). | edit migration `down()` only | gate: fresh migrate + rollback on SQLite lane in integration test |
| 2.6 | DB-FK-001/002: forward migration adding FK `asset_upload_sessions.asset_version_id → asset_versions.id` (nullable FK is legal on both drivers) and aligning `creator_applications.decided_by` to INT unsigned + FK → users.id (type must match users.id INT before the FK can exist). | new migration | integration: orphan insert now rejected; staging helpers updated to anchor the reviewer user row |
| 2.7 | ASSET-VAL-001/002: `AssetRules::FORMATS['otf']` accepts `OTTO` (0x4F54544F, CFF outlines) alongside `00010000`; WebP gains a FourCC rule (`RIFF` prefix AND `WEBP` at offset 8..11) enforced by `BasicAssetValidator`. | `AssetRules`, `BasicAssetValidator` | unit: OTTO otf passes, RIFF+WRONG fourcc fails, RIFF+WEBP passes |
| 2.8 | Contract manifest update: regenerate migration fingerprints + add the new columns/keys to `schema-contract.json` (deliberate, reviewed update per package semantics). | `scripts/database/schema-contract.json` | `--check-only` + fixtures green |

Push batch 2 → CI green (both engines + parity).

## Batch 3+ — recorded, executed in follow-up sessions (scope of this session if budget remains)

- Wave 3: TXN-001 3-state commit helper + conditional state transitions/row locks applied across PAY-001..006, CHK-001, ORD-001, FIN-001/003, OUT-001, CRT-001, AUTH-001, DEL-001, MKT-001, CART-001 (per audit remediation order).
- Wave 4: PAY-005 PayPal server-side `/capture` behind a mock PayPal HTTP lane; MinIO/ClamAV/Mailpit local-harness drills; full MySQL+MariaDB matrix already wired by the schema-contract-matrix workflow.

## Verification gates (every batch)

1. Local: `php vendor/bin/phpunit --testsuite Tests` + `--testsuite Security` green (SQLite lane).
2. Local: `php tests/run-schema-contract-fixtures.php` green.
3. Docs: SDD_LEDGER row, PROGRESS row, MEMORY delta, ADR-0027/0028 committed with the batch.
4. Remote: Actions run for the pushed batch completes green (main CI + schema-contract-matrix).
