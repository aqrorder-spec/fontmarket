# Plan — ASSET-S3 Batch C: S3-M02 direct presigned upload + immutable sealing

**Date:** 2026-12-27 · **Batch:** ASSET-S3-C · **Checkpoint:** S3-M02 of `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (§5 S3-M02)
**Baseline:** `21449c4` (S3-M01 freeze CLOSED; CI `51990974687` green)
**Addresses:** AST-S3-01 (upload proxied through PHP), AST-S3-04 (presigned upload URL reuse design gate).

## 1. Spec (invariants after this batch)

1. The upload INTENT can hand the creator a PRESIGNED PUT capability: bound to the session's SERVER-MINTED staging key, method PUT, the session's content-type contract, and an expiry capped by the session TTL window (never beyond it).
2. The capability is issued ONLY to the owning creator, ONLY while the session is `initiated`/`uploading`, NEVER after completion; foreign sessions resolve the same not-found as unknown ones (no existence reveal).
3. Completion of a DIRECT upload (bytes already at the staging key) verifies fail-closed BEFORE any version row exists: missing object ⇒ transport failure; size (via `sizeBytes()` — the AST-DC-06 HEAD seam, BEFORE the byte read) over the ceiling or ≠ declared ⇒ transport failure; measured checksum ≠ declared ⇒ transport failure.
4. Verified bytes are SEALED: the version row anchors a NEW server-minted quarantine key holding a COPY of the verified bytes; the staging key's object is deleted at seal time (best-effort, logged — durable retry is S3-M09's scope); the sealed key differs from the staging key so a re-PUT through a still-live presigned URL can NEVER mutate the accepted bytes.
5. The processor reads ONLY the version's (sealed) key — never the mutable staging key — by construction (ProcessUploadSession already keys everything off `version->objectKey`).
6. The PHP-proxied multipart path is RETAINED (API compatibility for the local/proxied adapter posture — the LocalFilesystemAdapter cannot presign) and goes through the SAME sealing step.
7. The presigned URL is returned to the client ONLY in the JSON capability response — never persisted (no DB column, no session flashdata, no log). GUARD-A's allowlist gains exactly ONE sanctioned wiring site.
8. The freeze net (S3-M01 CF-01..CF-10) stays green — the CAS machine, the state machine, the transport-gate failure semantics, ready-key immutability, and the purge race are unchanged.

## 2. Surface

New:
- `modules/Asset/Application/DTO/UploadCapability.php` — `{sessionId, method, url, expiresAt, requiredHeaders, maxBytes, checksumAlgorithm, mode}`.
- `modules/Asset/Application/Commands/IssueUploadCapability.php` — owner/status/TTL validation + `presignUpload()` wiring (the ONE sanctioned caller; adapter not presign-capable ⇒ null).
- `GET /creator/assets/sessions/{id}/capability` (JSON; 404 foreign/unknown, 409 non-active session, 403 denied, 200 `{mode: proxied, upload: null}` when the adapter cannot presign).

Changed:
- `CompleteUploadSession::handle($actor, $sessionId, ?string $receivedBytesPath = null)` — optional path = the direct mode; `sizeBytes()` pre-read size gate; the seal step (mint sealed key → copy → delete staging) on BOTH paths.
- `CreatorAssetsController::complete()` — direct mode when no multipart file is present.
- `app/Views/creator/assets/upload.php` — progressive enhancement: the per-session complete form tries the capability endpoint, PUTs directly, completes without the file; falls back to the multipart submit.
- `tests/characterization/AssetS3ContractFreezeTest.php` GUARD-A — the allowlist gains the sanctioned wiring file (the guard's message updates: from "unwired" to "wired ONLY here").

## 3. Tests (TDD, RED via CI first)

- `tests/unit/Modules/Asset/IssueUploadCapabilityTest.php` — capability bound to the server staging key + PUT + content-type + TTL capped by session window (presigning-adapter double records the call args); foreign ⇒ AssetNotFound; expired ⇒ InvalidUploadState; completed ⇒ InvalidUploadState; non-presignable adapter ⇒ null.
- `tests/integration/Modules/Asset/SealedCompletionTest.php` — direct completion seals (version key ≠ staging key, staging bytes gone, sealed bytes equal, session uploaded); missing object ⇒ AssetRejected + failed + zero version rows; declared-checksum mismatch on the direct path ⇒ failed + zero version rows; size gate via sizeBytes fires before the byte read (a giant object is never read — asserted through a counting adapter double); proxied path seals identically; post-seal re-PUT at the staging key cannot mutate the sealed bytes.
- `tests/feature/Modules/Asset/UploadCapabilityRouteTest.php` — 200 proxied-mode JSON on the local adapter; guest ⇒ login redirect; foreign session ⇒ 404; permission-less actor ⇒ 403; completed session ⇒ 409.

## 4. Execution venue

CI sole executor (local PHP unavailable). RED = tests-only commit (predicted: IssueUploadCapability lanes error class-absent; SealedCompletion lanes fail/TypeError on the direct signature; route lanes 404). GREEN = implementation commit; then closure ledger + audit §12.

## 5. Boundaries

- No new interface methods (`head()`/streaming are S3-M03; metadata-aware copy is S3-M04); no schema paths (PK/FK N/A; migrations:gate manifest unchanged); HARN-01..08 untouched; ADR-0037 tests stay green; no production credentials; the staging-key orphan after a post-seal re-PUT is RECORDED as the S3-M09 reconciliation input (forward risk, not fixed here).
