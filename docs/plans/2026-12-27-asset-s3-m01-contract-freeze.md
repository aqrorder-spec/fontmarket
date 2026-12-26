# Plan — ASSET-S3 Batch 1: S3-M01 contract freeze (characterization lanes)

**Date:** 2026-12-27 · **Batch:** ASSET-S3-A · **Checkpoint:** S3-M01 of the owner work order `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (§5 S3-M01)
**Baseline:** audit HEAD `09ce5c8` (CI `51978051075` + HARN-09 `51978050996` green) · **Zero drift** vs the work-order baseline (proven in `docs/audit/ASSET-S3/ASSET-S3-AUDIT.md` §1)
**Purpose:** protect HARN-01..08 and ADR-0037 — add characterization tests for the upload session lifecycle, ready-state rules, visibility, checksum, entitlement, grant redemption, cleanup idempotency BEFORE any production change of the direct-upload migration.

## 1. Spec (what must hold after this batch — invariants, not timing)

1. An incomplete session can never become ready (terminal fail paths recorded, never publishable).
2. Checksum/size mismatch fails closed (`uploading → failed`, `AssetRejected::atTransport`).
3. No entitlement ⇒ no private URL; every denial recorded before the throw.
4. A ready version's locator (final key) is immutable; promotion never overwrites; retry mints a fresh key.
5. The presigned URL is never persisted (grant row carries mode + expiry only).
6. Purge is idempotent and race-safe (conditional delete; complete-vs-purge resolves in the WHERE clause).
7. `presignUpload()` remains unwired at this batch's end (S3-M01 is freeze-only; wiring is S3-M02).
8. HARN-01..08 files/configuration byte-identical; ADR-0037 consistency tests stay green.

## 2. Tests (TDD lanes — all green-at-baseline characterization, no RED phase for this batch)

New `tests/characterization/AssetS3ContractFreezeTest.php` (suite `Tests`), SQLite lane, real commands over the existing seams (the FM-ST-15 staging precedent):

- **CF-01** lifecycle walk: initiate → complete (staged bytes) → process → ready; assert every intermediate status + the final-key root class + `asset_versions` row facts (checksum/size/contentType from the validator, storage_bucket label).
- **CF-02** transport mismatch: declared checksum ≠ bytes ⇒ `AssetRejected::atTransport` + session `failed` + `outcome_reason` recorded + NO version row (the bytes were never accepted).
- **CF-03** expired refusal: session past `expires_at` ⇒ `InvalidUploadState::sessionExpired`, row untouched (AST-DC-08).
- **CF-04** scan-before-ready: with a rejecting scanner double, promotion refuses (`AssetRejected::atScan`), version `rejected`, `hasPassedScan` gate proven by the machine's own assert (STR-006).
- **CF-05** ready immutability: second process on a ready session is the idempotent no-op; a NEW upload session for the same asset appends `version_no + 1` with a DIFFERENT final key (STR-007).
- **CF-06** entitlement-before-signing: `RequestDownload` with no/revoked entitlement ⇒ typed denial + `download_events` denied row recorded BEFORE the exception (assert the event row exists).
- **CF-07** grant redaction: the issued grant row carries `delivery_mode` + `expires_at` and NO url-shaped value in any column (AST-DC-07 regression lock).
- **CF-08** redemption atomicity: two sequential redeems of one grant ⇒ exactly one redemption event, second throws the typed transition failure (DEL-001 lazy-race lane over SQLite).
- **CF-09** purge idempotency + race: `deleteOneIfStillExpired` returns false for a session completed between select and delete; the sweep counts it as a survivor (not purged), zero audit rows for it.
- **CF-10** visibility roots: `ObjectKey::forFinal(private-master)`/`(public)`/`(derived)` prefix mapping + `quarantine-staging` refused by `InitiateUploadSession` as a creator-supplied class.

Optional guard lane (architecture-style, mirrors `EngagementAuditDocsConsistencyTest`): assert the ASSET-S3 audit books stay consistent (the work-order file present, the findings table rows = 9, disposition wording contains `VERIFIED` + `zero drift`).

## 3. Execution venue

Local PHP unavailable (re-verified this session) — **CI is the sole executor**. Characterization lanes must pass against the UNCHANGED implementation on the first run; any failure is either a lane bug (fix the lane, never the app) or a genuine contract discovery (STOP and report per the work order §8).

## 4. Boundaries

- Tests-only + docs; **zero production-code changes**; zero schema paths (PK/FK audit N/A — `migrations:gate` manifest unchanged); HARN-01..08 untouched; no presign wiring (that is S3-M02); no interface edits (S3-M03/M04 scope).
- Acceptance = the work order's S3-M01 checklist: contract tests green vs unchanged implementation; HARN-01..08 unchanged; ADR-0037 tests green; protected interfaces/ transitions documented (in the closure ledger row + this plan); no production credentials requested.

## 5. Closure

Ledger rows (PROGRESS/MEMORY/SDD) + append-only `ASSET-S3-AUDIT.md` §10 batch closure with run IDs; then the next recommended batch is **S3-M02** (direct presigned upload + immutable sealing) per the work order.
