# Asset–S3 Distributed Consistency audit — remediation plan

**Date:** 2026-12-25 · **Baseline:** `main @ 831859d` (the P2-RR-07/08/09 closed
tree; CI `51628333905` green) · **ADR:** ADR-0037 · **Priority:** P2 hardening
wave (storage/delivery) — the audit stream mandated after the financial
follow-up's release-gate interpretation ("the Asset–S3 audit can continue as
a separate audit stream" once all three P2 items closed; issues #2/#3/#4 all
closed, CI green on the final SHA).

**Method:** REA of the Asset/Delivery storage seams at `831859d`
(`modules/Asset/Application/Commands/{InitiateUploadSession,CompleteUploadSession,ProcessUploadSession,RequestAssetDownload}.php`,
`modules/Asset/Infrastructure/Adapters/Storage/*`,
`modules/Asset/Infrastructure/Repositories/AssetUploadSessionRepository.php`,
`modules/Delivery/{Application/Commands/RequestDownload,Application/Queries/EntitlementAuthorizationQuery,Presentation/DownloadsController,Config/DeliveryRules,Config/Tasks wiring}`,
`app/Config/Tasks.php`, `app/Common/Boot/ProductionPostureGuard.php`).

## 1. Findings ledger (verified in source at the baseline)

### Already-closed register (verified during REA — NO work items)

| Item | Evidence at baseline |
|---|---|
| Attempt limit `-1` posture | SET-001 wave 4: the LIVE `DeliveryPolicyInterface` seam (`SettingsBackedDeliveryPolicy`) reads persisted `Marketplace.downloadAttemptLimit`; the `-1` constant is only the documented fallback (owner TBD). |
| DB-FK-001 (`asset_upload_sessions.asset_version_id`) | `2026-12-23-092000_AddMissingForeignKeys.php` (nullable FK, preflight-guarded). |
| ASSET-VAL-001/002 (OTF CFF / WebP FourCC) | Remediated in the wave-2 batch (`BasicAssetValidator`). |
| Presigned URL never in logs/audit/views | `RequestDownload` audit context carries no url; `DownloadsController` never echoes the URL into a view; locked by `RequestDownloadTest` assertions. |

### Open findings (this wave's work items)

| ID | Finding (root cause, source evidence) | Severity |
|---|---|---|
| AST-DC-01 | **The expired-session purge seam is dead code AND deletes rows without bytes.** `AssetUploadSessionRepository::purgeExpired()` has ZERO callers (not in `Config\Tasks`, not invoked anywhere; `asset:process-queue` drains only post-completion states), and even if called it deletes `initiated`/`uploading` session ROWS while leaving their staged STAGING OBJECTS in the bucket forever (a session in `uploading` may already have staged bytes — `CompleteUploadSession::put()` runs before any version row exists). | P2 |
| AST-DC-02 | **`ProcessUploadSession` advances session and version as two SEPARATE non-transactional writes.** `advance()` (session row) + `advanceVersion()` (version row) at the `uploaded→quarantined` and `quarantined→scanning` stages run outside any transaction (lines 114-123). A crash between the two writes wedges the machine permanently: session=QUARANTINED while version=UPLOADED, and the resumable re-run then asserts `uploaded→scanning` on the version — an invalid edge → `InvalidUploadState` forever (poison). Additionally the writes are not compare-and-set: two concurrent `asset:process-queue` workers (scheduled every minute + crash-retry overlap) both pass `TransitionGuard` on stale reads, double-insert `asset_scan_results`, and promote TWICE — minting two different final keys with the second `versions->update()` overwriting the first (an STR-007 immutability violation at the row level, plus an orphaned first final object). | P2 |
| AST-DC-03 | **Orphaned objects by design, with no cleanup lane.** (a) SUCCESSFUL promotion copies quarantine→final but never deletes the STAGING object — every successful upload leaks its staging object forever (unreferenced by any row after `promoteKey()`). (b) FAILED promotion (DB transaction fails after `storage->copy()`) leaves the fresh FINAL object — the docblock says "left for cleanup" but no cleanup mechanism exists anywhere in the codebase. | P2 |
| AST-DC-04 | **S3 scan temp-file leak.** `S3SigV4Adapter::localReadablePath()` materializes `/tmp/fm-s3-*` ("cleanup is the caller's" per the interface docblock) but `ProcessUploadSession` never releases the path — every S3-hosted scan leaks a full-size temp file. The caller cannot blindly `unlink()` either: `LocalFilesystemAdapter::localReadablePath()` returns the LIVE object path (unlinking would destroy the object). The seam needs an adapter-interpreted release. | P2 |
| AST-DC-05 | **`asset.s3.useHttp=true` is accepted by config but refused by the transport.** The adapter derives an `http://` scheme from the env flag while `CurlS3HttpTransport` pins `CURLOPT_PROTOCOLS = CURLPROTO_HTTPS` — every request dies in a cryptic curl protocol error. The S3-compatible-gateway lane (ADR-0022 owner decision, LocalStack/MinIO per the external-integration plan) needs the plaintext posture for local endpoints, and production has NO posture gate for it. | P2 |
| AST-DC-06 | **The proxied stream loads the FULL object into RAM BEFORE the size guard fires.** `DownloadsController::stream()` calls `storage->get($objectKey)` (whole object into a PHP string) and only then checks `strlen($bytes) > PROXIED_MAX_BYTES` — for an oversized object the guard is decorative; the worker OOMs first. The seam has no size-read operation (`exists()` only). | P2 |
| AST-DC-07 | **The presigned URL is persisted raw as a bearer credential at rest** (audit prompt item DEL-002). `RequestDownload` (Delivery) passes the presigned URL into `DownloadGrant::issue()` → the `download_grants.url` column (VARCHAR 500) keeps the live bearer credential until row purging; nothing ever READS it (redemption works from `object_key`), so the column is pure credential-at-rest exposure on any DB read/backup/leak. | P2 |
| AST-DC-09 | **DISCOVERED during batch C remediation (latent P0-class route defect): `AssetServicesProvider` shipped with a fatal PHP syntax error since its introduction commit (`35eb3d2`).** Line 67 of the multi-line `RuntimeException` message dropped its `.` concatenation operator — the class cannot parse. NO test ever loaded the chain (the delivery feature lanes resolve the use cases directly with fakes, and the guest route lanes return before the service resolution), so CI stayed green while the AUTHENTICATED buyer download request/stream routes (`POST /account/downloads/{id}` + `/latest` — the DownloadsController's `DeliveryServices::redeemGrant()`/`requestDownload()` chain) would fatal on the first real request. The new `ProxiedStreamSizeGuardTest` feature lanes load the chain for the first time and caught it. | P0-latent |
| AST-DC-08 | **`CompleteUploadSession` accepts expired sessions and updates the session row non-conditionally.** (a) No `expires_at` check on the entry path — the TTL contract is enforced only by the (dead, per AST-DC-01) purge seam. (b) Inside the completion transaction, `sessions->update($session)` is not a CAS: a purge deleting the row mid-complete (the exact race AST-DC-01 introduces once the purge is scheduled) yields a silent 0-row update, a committed version row whose session anchor is gone, and — after the purge also deletes the staging object — a version that self-heals only via an audited rejection. The window must be closed by failing the completion loudly instead. | P2 |

## 2. Batch A — upload-machine consistency (AST-DC-02 + AST-DC-08)

### Design (code changes)

1. **`modules/Asset/Domain/Contracts/AssetUploadSessionRepositoryInterface` + `AssetVersionRepositoryInterface`:** additive compare-and-set methods `updateWhenStatus(int $id, UploadStatus $expected, AssetUploadSession|AssetVersion $next): bool` — builder `UPDATE ... WHERE id = ? AND status = ?`, affected-rows === 1 → true. Same implementation added to the real repositories and the test fakes (`FakeUploadSessionRepository`, `FakeAssetVersionRepository`, `CountingAssetVersionRepository` where applicable).
2. **`ProcessUploadSession`:** each stage pair (`uploaded→quarantined`, `quarantined→scanning`, `scanning→validated`) becomes ONE `db_connect()` transaction wrapping BOTH CAS updates (session AND version, both expected against the in-memory pre-state). Any CAS false → rollback + typed `UploadTransitionConflict` (new exception: "another worker advanced this session/version"). The final `scanning→validated` pair merges with the existing scan-row insert semantics? No — the scan insert stays in its own durable write before the pair (stage ordering preserved); the pair only advances the two machine rows.
3. **`CompleteUploadSession`:** (a) entry guard: `session->expiresAt` strictly in the past (clock-compared) → typed `InvalidUploadState::sessionExpired()` — no row mutation (expired rows are purge material), buyer/creator must start a new session; (b) the `uploading→uploaded` update inside the completion transaction becomes `updateWhenStatus(UPLOADING)` — 0 rows → typed `UploadTransitionConflict` + rollback (the version insert rolls back with it; the purge-race window from AST-DC-08(b) closes).

### Tests

**Unit/integration (`tests/integration/Modules/Asset/UploadLifecycleWithFakesTest` stays green unchanged + new `tests/unit/Modules/Asset/UploadStageAdvanceTest`):** CAS failure on session (second worker) → typed conflict, no scan insert, no promote; CAS failure on version → same; expired-session completion → typed `InvalidUploadState`, row untouched; complete-after-purge simulation (fake repo row removed before the transaction) → typed conflict and NO version row committed.

## 3. Batch B — object hygiene (AST-DC-01 + AST-DC-03 + AST-DC-04)

### Design

1. **AST-DC-04 seam:** additive `StorageAdapterInterface::releaseLocalPath(string $path): void` — the adapter interprets its own path contract: `LocalFilesystemAdapter` no-ops (live object); `S3SigV4Adapter` unlinks ONLY files it materialized (path inside `sys_get_temp_dir()` with the `fm-s3-` prefix); `S3SigV4UnavailableAdapter` keeps its throw-everything posture; test fakes no-op. `ProcessUploadSession` wraps the scanner call in try/finally releasing the staging path.
2. **AST-DC-03:** in `promote()`: after `transCommit()` → best-effort `storage->delete($version->objectKey->value)` (the PRE-promotion in-memory version still carries the staging key; the committed row carries the final key) — failures logged, never thrown; in the rollback path → best-effort `storage->delete($finalKey)` (a key minted by THIS attempt, referenced by no committed row).
3. **AST-DC-01:** new `modules/Asset/Application/Commands/PurgeExpiredUploadSessions` use case + thin `asset:purge-sessions` spark command (`modules/Asset/Presentation/Commands/AssetPurgeSessionsCommand.php`): repository additive `findExpiredPreCompletion(string $cutoff): list<AssetUploadSession>` + `deleteOneIfStillExpired(int $id, string $cutoff): bool` (conditional single-row `DELETE ... WHERE id = ? AND status IN (initiated, uploading) AND expires_at < ?`); per actually-deleted row → best-effort staging-object delete + audit row (`asset.upload_session_purged`, context: staging key, expiry). `Config\Tasks` gains `$scheduler->command('asset:purge-sessions')->hourly()`; SCHEDULER runbook gains the cron line.

### Tests

Unit lane for the use case (fake repo + counting storage + spy audit): expired initiated/uploading purged with object+audit; non-expired and post-completion rows untouched; conditional-delete race (status flips between select and delete) → row kept, no object delete; storage-delete failure → row still gone, audit still written, no exception. Command lane: thin spark command output (CLI::write smoke via direct use-case call — the command stays a pass-through).

## 4. Batch C — transport + delivery hardening (AST-DC-05 + AST-DC-06 + AST-DC-07)

### Design

1. **AST-DC-05:** `CurlS3HttpTransport` allows `CURLPROTO_HTTP | CURLPROTO_HTTPS` (the scheme is chosen in-process from explicit owner config; TLS peer/hostname verification and the no-redirect posture stay); `ProductionPostureGuard` gains a storage violation: production + env-selected S3 adapter + truthy `asset.s3.useHttp` → ack-able plaintext-transport violation (the existing storage-deferral family).
2. **AST-DC-06:** additive `StorageAdapterInterface::sizeBytes(string $objectKey): ?int` — Local: `filesize()`; S3: HEAD + `content-length` (transport seam: `S3HttpResponse` gains optional headers captured via `CURLOPT_HEADERFUNCTION`); missing → null; non-200/404 → fail closed. `DownloadsController::stream()` checks the size BEFORE `get()`: `null` size → fall through to the existing get()-null 404 path; size > cap → the 403 guard error, object never ferried.
3. **AST-DC-07:** `RequestDownload` (Delivery) passes `null` as the grant's url (the URL still returns to the buyer in `TemporaryAccess` — the redirect target; the grant row carries mode + expires_at only); data migration `2026-12-25-RedactPresignedGrantUrls.php` nulls existing `download_grants.url` values (deliberately irreversible — documented in `down()`).

### Tests

Unit: adapter sizeBytes (S3 scripted HEAD incl. content-length/404/fail-closed; local filesize/missing); guard violation surface (production + useHttp posture); transport header capture. Delivery: grant rows never carry a URL (presigned lane asserts `url` null on the row while `TemporaryAccess->url` still redirects); migration idempotence on re-run. Feature: the existing `DownloadAccessTest` stream lanes stay green; a size-guard lane (oversized object → 403 before read; adapted fake returning size > cap).

## 5. Verification gates (per batch, then combined)

Focused unit → module integration → full local suite (`vendor/bin/phpunit --testsuite Tests` with the static PHP 8.4 bulk runtime) → Security suite → push → GitHub Actions CI (MySQL 8.4) green on the pushed SHA → next batch. No schema change in any batch EXCEPT the data-only redaction migration in C (no table manifest impact; the gate manifest and the MySQL-lane teardown lists are untouched). Every migration is audited for PK/FK alignment before push (rule #6): the redaction migration touches no keys.

## 6. Documentation & issue closeout (after CI green, never before)

1. `docs/ADR/ADR-0037-asset-s3-distributed-consistency-remediation.md` (decisions above with the findings matrix).
2. This plan gains the batch ledger (commit / CI run / resolution evidence per batch).
3. `docs/PROGRESS.md` one row for the wave; `docs/SDD_LEDGER.md` change-log entry; `docs/MEMORY.md` session note.
4. GitHub issues #5/#6/#7 (one per batch, opened with the finding IDs) closed only with green CI evidence on the final SHA of each batch.
5. Final report: findings table (ID / commit / tests / CI run / issue state) + explicitly-unproven items (real-AWS behavior remains owner-side per the external-integration plan; the S3 lanes stay contract-scripted).

## 7. Batch ledger (execution record)

| Batch | Findings | Commit | CI evidence | Resolution |
|---|---|---|---|---|
| A | AST-DC-02, AST-DC-08 | `e109926` | CI `51633060040` SUCCESS + matrix `51633059951` SUCCESS (first round, no CI-feedback rounds) | Issue #5 CLOSED: stage pairs atomic + CAS-fenced (`updateWhenStatus` on both repositories, typed `UploadTransitionConflict`); `CompleteUploadSession` enforces the TTL window up front + CAS-fences the completion (the mid-flight purge race rolls the version insert back — proven on the REAL repository/DB lane). |
| B | AST-DC-01, AST-DC-03, AST-DC-04 | `18c3702` + `e0bb47a` | CI `51637004774` SUCCESS on the complete tree (one CI-feedback round: the session-repo gateway patch missed the batch file list — runs `51634656515`/`51636874751` diagnosed the abstract-method fatal) | `asset:purge-sessions` scheduled hourly with bytes+audit per purged row (conditional per-row delete resolves the complete-vs-purge race); promotion deletes the staged object after commit + the fresh final key on refusal (both best-effort); `releaseLocalPath()` seam releases scan temp materializations (S3 unlinks exactly its own `fm-s3-*` files; local no-ops). |
| C | AST-DC-05, AST-DC-06, AST-DC-07, **AST-DC-09 (discovered)** | `0749454` + `e0bb47a` + `9f149a1` | CI `51638148712` + Schema Contract Matrix `51638148794` SUCCESS on `9f149a1` (two CI-feedback rounds: the same gateway patch + the schema contract learning the redaction migration — matrix `51636874668` diagnosed the inventory diff; the fixtures expectations resynced after the prior waves' drift) | Transport honors the configured scheme (HTTP allowed for the local S3-compatible-gateway lane; production gains an ack-able PLAINTEXT-HTTP posture violation); `sizeBytes()` seam (S3 HEAD content-length / local stat) with the proxied-stream pre-read cap; grant rows stop persisting the presigned URL (+ the irreversible data redaction migration); the latent `AssetServicesProvider` parse error repaired and the authenticated stream/request route chain loaded by tests for the first time. |

## 8. Closeout (2026-12-25)

All three batches CLOSED with green evidence on the final SHAs; issues
#5/#6/#7 closed with the evidence ledger; ADR-0037 + this plan + PROGRESS +
SDD_LEDGER + MEMORY record the wave. **Explicitly unproven (owner-side,
unchanged): live AWS S3 behavior (credentials, bucket policy, reachability)
and the LocalStack/MinIO live lane — the S3 lanes remain contract-scripted
(mock transport) per the external-integration plan.** No further agent-side
audit streams remain open.
