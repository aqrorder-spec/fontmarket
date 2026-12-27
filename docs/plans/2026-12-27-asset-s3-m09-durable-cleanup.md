# Plan — ASSET-S3 Batch J: S3-M09 durable cleanup + reconciliation

**Date:** 2026-12-27 · **Batch:** ASSET-S3-J · **Checkpoint:** S3-M09 of `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (§5 S3-M09)
**Baseline:** `2e77a7c` (S3-M08 closure; CI run pending verification — the closure-docs-only batch)
**Addresses:** AST-S3-07 — the best-effort-only delete paths.

## 1. Spec (invariants after this batch)

1. **Every failed object delete becomes DURABLE retry work (the core of AST-S3-07: "no critical best-effort-only delete path"):** a new `asset_cleanup_jobs` ledger (job_kind + object_key + status pending|done|dead + attempts + last_error + next_attempt_at). The existing best-effort failure points (ProcessUploadSession's quarantine/final cleanup, CompleteUploadSession's post-seal staging delete) CAPTURE their failures into the ledger — the deleteQuietly log line gains a durable row. The enqueue is IDEMPOTENT (unique object_key + kind: an existing pending row is returned, never duplicated).
2. **The retry processor (`ProcessCleanupJobs` + the hourly `asset:cleanup-orphans` command):** bounded batch per run; each due job (next_attempt_at reached) attempts the delete through the storage seam; success → `done` (closed); failure → attempts++ + BOUNDED EXPONENTIAL backoff (2^attempts hours, capped at 24h); after 5 attempts → `dead` (the terminal/dead-letter state — operator visibility via the audit row + the command summary). Idempotent: a done/dead row is never re-attempted; duplicate events are safe (the unique key + the status transition guards).
3. **The reconciliation lane (`ReconcileReadyReferences`, folded into the same command run):** for every READY version (bounded batch): `sizeBytes()`/exists check → a MISSING object for a ready row is an ALERT-ONLY audit row (`asset.ready_object_missing`) — NEVER a delete, never a DB mutation of the ready state (the referenced-ready-object-never-deleted invariant, made operational). The expired-staging reconciliation remains the existing purge's domain (hourly, M02's AST-DC-01 lane); the crash-between-promotion-and-DB window remains the M02-designed retry semantics (validated → fresh-key re-promotion) — both are DOCUMENTED as the covered reconciliation surfaces in the closure.
4. **No secrets ride the ledger:** the last_error is truncated + carries storage failure messages only (never URLs, never presigned values — the audit redaction posture).
5. Schema: ONE new table — the FIVE-surface manifest resync (gate EXPECTED_TABLES 73→74; schema-contract.json expected_tables/columns/PK/FK(none — no FK: the ledger is self-contained evidence)/unique + migration_files fingerprint 40; the fixtures-runner counts; the architecture inventory 39→40; Table::truncateMaster). PK/FK audit (rule #6): the ledger has NO FK by design (an evidence row must outlive its referenced rows — deleting a version must never cascade-delete the pending cleanup evidence).

## 2. Surface

New: the migration; `AssetCleanupJob` entity + `CleanupJobStatus`; `AssetCleanupJobRepositoryInterface` (enqueueIfAbsent, findDueBatch, markDone, markFailed, markDead, findFor? operator stats); `ProcessCleanupJobs`; `ReconcileReadyReferences`; `AssetCleanupOrphansCommand`; the wiring (DatabaseProvider/Services/Tasks hourly). Changed: `ProcessUploadSession::deleteQuietly` + `CompleteUploadSession`'s staging-delete failures (the durable capture); the 5 manifest surfaces; Table.php.

## 3. Tests (TDD, RED via CI first)

- `tests/unit/Modules/Asset/CleanupRetryLedgerTest.php` — the use-case lanes (fake repo + counting storage): a failed delete creates the pending row; a successful retry closes it (done); the bounded backoff schedule (2^n hours, the 24h cap); the 6th failure terminates (dead + the audit row); a done row is never re-attempted (duplicate-safe); the enqueue of an existing pending row returns it (no duplicate); the ledger's last_error never contains 'http' (the redaction lane).
- `tests/integration/Modules/Asset/CleanupJobsRepositoryTest.php` — the migration + the real repository: the round-trip (created_at stamped), the unique (object_key, kind) rejecting duplicates, the due-batch selection (future next_attempt_at excluded, done/dead excluded), the stats aggregation.
- The wiring lane (in the unit file): a ProcessUploadSession promotion whose quarantine delete FAILS (a storage double that throws on delete) → the pending cleanup row exists + the promotion itself stands (the durable capture NEVER endangers the master outcome).
- RED predictions: class-absent fatals (the entity/enum/repo interface/use cases) + the missing-table failures on the repository lanes.

## 4. Execution venue

CI sole executor. RED = tests-only; GREEN = the atomic surface + the 5-manifest resync; CI-feedback rounds as diagnosed; then the closure ledger (audit §19 + PROGRESS/MEMORY/SDD_LEDGER).

## 5. Boundaries

The outbox-vs-ledger design note: the retry work is a TABLE (not the transactional outbox) because the enqueue point is a CATCH block (post-commit by definition — there is no transaction to ride). The S3-M10 proof + the production-gap register are M10's lane. Zero composer changes; no production credentials; HARN-01..08 untouched.
