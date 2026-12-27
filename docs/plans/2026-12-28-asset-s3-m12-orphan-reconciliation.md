# Plan — ASSET-S3 Batch M: S3-M12 complete orphan reconciliation (the durable object-intent ledger + the reconciler)

**Date:** 2026-12-28 · **Batch:** ASSET-S3-M · **Checkpoint:** S3-M12 of `docs/audit/ASSET-S3/ASSET-S3-REAUDIT-REMEDIATION-M11-M15.md` (§5)
**Baseline:** the S3-M11 closure `aa71b1b` (CI + proof + harn09 green at `07dbdf1`)
**Addresses:** the re-audit's M12 finding — M09 delivered the cleanup ledger + the alert-only ready-reference reconciliation, but the two crash windows that leave UNREFERENCED bytes with NO capture at all are still open: (a) the sealed-copy rollback (the promotion copy lands at the fresh final key BEFORE the ready transaction — a crash between copy and commit leaves the bytes with no DB row and no ledger row) and (b) the preview derivative (the derived PUT succeeds, the derivative row insert then fails/crashes — the object exists, the row does not).

## 1. The design (the work order §5.3's operation-intent pattern, minimal)

**The durable object-intent ledger (`asset_object_intents`, NEW table):** ONE row per (intent_kind, object_key) — the unique key; recorded BEFORE the object-storage operation that can orphan, closed after the reference exists.

- `intent_kind`: `'sealed-final'` (the promotion copy target) | `'preview-derivative'` (the derived object) — vocabulary extensible evidence.
- `state`: `pending → referenced | cleanup_pending → done | dead`.
- `expected_version_id` (nullable): the parent reference the operation targets — INFORMATIONAL only.
- `attempts`/`next_attempt_at`/`last_error` (redacted): the work-order minimum schema's retry fields — the ACTIVE retry machinery stays the M09 ledger's; these are the schema-compliance fields.
- **PK/FK audit (user-mandated):** PK `id BIGINT UNSIGNED AUTO_INCREMENT` (the repository floor convention); **ZERO foreign keys BY DESIGN** (the M09 posture, verbatim): intent evidence must OUTLIVE the rows it references — a version row deleted while its orphan intent is still pending must never cascade-delete the pending reconciliation work. `expected_version_id` is deliberately NOT an FK for exactly that reason.
- Keys: UNIQUE (intent_kind, object_key) = the idempotent record; KEY (state), KEY (next_attempt_at) = the reconciler's bounded selections.

**The capture (both windows, the master path never endangered):**
1. `ProcessUploadSession::promote()` — record the intent for the fresh final key BEFORE `storage->copy()`, mark `referenced` after the ready transaction commits. Rollback path: the intent stays `pending` (the rollback's best-effort delete + M09 capture already ran; a surviving intent self-heals through the reconciler — a delete job for an already-deleted key is a harmless 404-OK closure). A ledger failure degrades to the log line (the frozen capture-never-endangers-the-master invariant, `deleteQuietly` posture).
2. `GeneratePreviewDerivative::generate()` — record the intent BEFORE `storage->put()`, mark `referenced` after the derivative row persists (GENERATED), mark `done` when the PUT itself failed (no bytes ever landed). A crash/insert-failure leaves `pending` → the reconciler.

**The reconciler (`ReconcileObjectIntents`, new command):** bounded batch per run.
- Phase 1 (the closure sweep): `cleanup_pending` intents whose `object-delete` job closed → intent `done`/`dead` (the ledger's own closure, audited).
- Phase 2 (the orphan candidates): `pending` intents older than the grace horizon (`AssetRules::OBJECT_INTENT_GRACE_SECONDS`, default 3600s — comfortably beyond any in-flight copy/transaction window; NEEDS_REVIEW, PRD-silent). For each: **the reference re-check NOW** — `versions->objectKeyExists(key)` OR a `generated` derivative row `findByObjectKey(key)` (the single reference oracle, composed from the EXISTING repository seams): referenced → `referenced` (delete cancelled) + audit; unreferenced → the M09 durable ledger enqueue (`object-delete`) + intent `cleanup_pending` + audit.
- Idempotent: the state machine never re-selects a processed row; the M09 (kind, key) unique makes duplicate enqueues safe. Bounded: the limit applies to both phases. Inventory failure → the exception propagates, ZERO deletes scheduled (fail-closed).

**The processor's pre-delete re-check (the work order §5.3's last bullet):** `ProcessCleanupJobs` gains the reference oracle as OPTIONAL deps (`?AssetVersionRepositoryInterface`, `?AssetPreviewDerivativeRepositoryInterface` — null = the exact current behavior, every existing test unchanged): a due delete whose key has BECOME referenced (the reconciler→processor race window) is REFUSED — the row closes with the skip note + the `asset.cleanup_referenced_skip` audit row, never a destructive delete.

**The inventory strategy decision (work order §5.4, documented):** the durable intent ledger is the PRIMARY orphan-candidate source — the provider inventory/batch-listing lane is NOT added to the adapter (no generic listing surface, no pagination tokens, no partial-listing risk); this is the deliberate documented choice.

## 2. Spec (invariants after this batch)

1. A rolled-back sealed copy leaves a DURABLE pending intent (the crash window closed: intent-before-copy).
2. A failed preview insert leaves a DURABLE pending intent (the second window).
3. The reconciler finds BOTH orphan kinds past grace and schedules them through the M09 durable cleanup ledger.
4. A referenced ready master is NEVER scheduled for delete (the reference re-check); a referenced generated derivative is never scheduled either.
5. A reference that appears after the candidate was found cancels the delete (the re-check happens at reconcile time, before any enqueue).
6. Grace is configurable and honored (fresh intents untouched).
7. Reconciliation is idempotent (state machine + the M09 unique) and bounded (limit per phase).
8. A ledger/inventory failure schedules NOTHING (fail-closed).
9. The cleanup processor re-checks references before deleting (the race window closed) and refuses a referenced object.
10. Audit rows record the reconcile decisions; no credentials/signed URLs ride any row (redaction posture unchanged).
11. Zero changes to the frozen areas: upload session state machine, CAS transitions, immutable ready assets, opaque keys, quarantine/private-master/derived separation, entitlement checks, the outbox/audit transactional boundaries.

## 3. Surface

**Schema (1 migration, the repository's forward-only standard):** `modules/Asset/Database/Migrations/2026-12-28-090000_CreateAssetObjectIntents.php` + the SEVEN registration surfaces resynced atomically (M09's checklist): MigrationsGateCommand EXPECTED_TABLES 74→75; schema-contract.json (expected_tables 75, required_columns +the 10 columns, PK 63→64, unique 60→61 (+intent_kind,object_key), required_indexes 52→54 (+state, +next_attempt_at), FK 98 UNCHANGED — FK-free by design; migration_files 40→41 + the blob fingerprint; module counts 40/63/616→41/64/626); fixtures-runner counts; Table::truncateMaster; MigrationInventoryTest 40→41; the audit/progress ledgers.

**Domain:** `ObjectIntentState` (pending|referenced|cleanup_pending|done|dead), `ObjectIntent` entity, `ObjectIntentRepositoryInterface` (record, findFor, findPendingBeyond, findCleanupPending, save, markReferenced, markDone).
**Application:** `ReconcileObjectIntents`; capture wiring in `ProcessUploadSession` + `GeneratePreviewDerivative` (optional nullable dep, quiet degradation); the reference re-check in `ProcessCleanupJobs` (optional deps).
**Infrastructure:** `AssetObjectIntentsModel`, `DatabaseObjectIntentRepository`; DatabaseProvider/Services factories + threading; the `asset:reconcile-object-intents` spark (bounded 25/run) + hourly Tasks line.
**Tests:** RED `tests/unit/Modules/Asset/ObjectIntentReconciliationTest.php` (the work order §5.2's ten lanes + the processor re-check lane) + `tests/_support/Asset/FakeObjectIntentRepository.php`; GREEN adds `tests/integration/Modules/Asset/ObjectIntentsRepositoryTest.php` (the real-repository lanes: round-trip, unique rejection incl. the raw DB-constraint lane, the horizon/bounded selections, the state transitions).

## 4. Tests (TDD, RED via CI first)

RED = the lanes + the fake WITHOUT any production surface (the M09 absence shape: the suite errors on the missing ObjectIntent classes; the capture lanes fail on the missing wiring). GREEN = the ledger + the reconciler + the capture wiring + the schema + the resync. Regression = the full suite + the migration gate chain + the schema-contract matrix (MySQL 8.4 + MariaDB) on the same commit.

## 5. Boundaries (the work order §2.2 frozen areas — honored)

No provider listing added to the storage adapter (the documented inventory decision); no changes to the frozen state machine/CAS/opaque-key/visibility/entitlement/outbox surfaces beyond the two nullable capture seams; no composer change; no production credentials; migration forward-only with the PK/FK audit recorded; HARN-01..08 untouched; PG-S3 items unchanged.
