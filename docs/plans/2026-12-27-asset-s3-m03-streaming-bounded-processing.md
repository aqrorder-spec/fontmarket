# Plan — ASSET-S3 Batch D: S3-M03 streaming + bounded processing

**Date:** 2026-12-27 · **Batch:** ASSET-S3-D · **Checkpoint:** S3-M03 of `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (§5 S3-M03)
**Baseline:** `7ed6400` (S3-M02 closure; CI `51997140626` + harn09 `51997140639` green, first-hand via the GitHub API)
**Addresses:** AST-S3-05/06 (memory-heavy validation/scanning/processing).

## 1. Spec (invariants after this batch)

1. The storage seam gains a STREAMING read primitive (the S3-M03-sanctioned additive interface extension recorded by S3-M01's "no interface edits (S3-M03/M04 scope)" note): `readToStream($objectKey, $destination, ?$maxBytes)` streams object bytes into a caller-owned writable stream — NO whole-object string ever materializes in PHP memory on this seam. Missing object ⇒ fail-closed `missingObject` (the `localReadablePath` contract, NOT `get()`'s nullable). An in-flight byte cap aborts the transfer when exceeded — an INDETERMINATE size (HEAD null) can never overflow the worker.
2. The S3 materialization seam `localReadablePath()` becomes HEAD-first + bounded + streamed: size resolves via `sizeBytes()` BEFORE any byte transfer (missing ⇒ `missingObject`; over the workspace bound ⇒ typed `sizeCapExceeded` with ZERO bytes transferred); the bytes stream to the temp file through the transport's streaming seam (curl `CURLOPT_FILE` — the response body never becomes a PHP string; the `get()` → `tempnam` → `file_put_contents` double in-memory copy is gone); a failed transfer unlinks the partial temp file; the materialization registers in a BOUNDED per-process workspace whose concurrency cap (default 4 outstanding) fails closed — a caller that never releases cannot leak an unbounded number of temp files.
3. The two full-body `get()` reads in the processing path are RETIRED: the direct-completion verification read (CompleteUploadSession:202) measures size/checksum from the bounded local file (`hash_file` streams internally); the validated-stage content gate (ProcessUploadSession:174) validates magic/extension/size/checksum from the SAME single bounded materialization the scanner already consumed — ONE download serves scan + validation, and the widened `finally` releases the temp file on success, rejection, and crash-abort paths.
4. The proxied buyer delivery (DownloadsController:123) streams: the pre-read HEAD guard stays primary; the read itself flows through `readToStream` with the `PROXIED_MAX_BYTES` in-flight cap — an indeterminate size can no longer cause an unbounded read (the old post-read `strlen` defense fired only AFTER the unbounded read when `sizeBytes()` answered null). In-bounds bytes still reach the response body (bounded by policy by construction).
5. The validator gains PATH lanes with IDENTICAL verdict semantics: `checkTransportFile()` + `validateContentFile()` produce byte-identical violation strings and identical pass facts (checksum/size/mime/extension) vs the bytes lanes for the same material — the comparison core is ONE shared private method, so the lanes cannot drift.
6. Crash recovery: stale materialized temp files (`fm-s3-*` older than the TTL — a worker killed mid-download leaves a DB-anchorless file) are swept by a scheduled spark command (`asset:sweep-temp-files`, hourly via Tasks.php); fresh files and foreign temp files are never touched.
7. The frozen contracts stay green: S3-M01 CF-01..CF-10 + GUARD-A/B, S3-M02 SealedCompletion/capability lanes, AST-DC-04 (releaseLocalPath contract), AST-DC-06 (HEAD-first guards), the proxied-stream guard lanes — violation wording byte-identical downstream.

## 2. Surface

New:
- `StorageAdapterInterface::readToStream(string $objectKey, $destination, ?int $maxBytes = null): void` — additive interface method; ALL implementers updated atomically in-batch (modules: LocalFilesystemAdapter, S3SigV4Adapter, S3SigV4UnavailableAdapter; test doubles: CountingStorageAdapter, FakeStorageAdapter(_support/Delivery), StreamGuardSpyStorage + RecordingStorageAdapter + FailingDeleteStorageAdapter + PresigningStorageDouble + CommandStorageDouble + CountingStorage(SealedCompletionTest)).
- `S3HttpTransport::sendToStream(method, url, headers, body, $destination, ?int $maxBytes): S3HttpResponse` — the transport streaming seam (curl: `CURLOPT_FILE` + counting write callback that aborts on cap; fake: writes the scripted body in 8KB chunks enforcing the same cap).
- `modules/Asset/Infrastructure/Adapters/Storage/TemporaryWorkspace.php` — bounded per-process registry (static outstanding map + concurrency cap 4 + bound + `TEMP_FILE_PREFIX = 'fm-s3-'` + `sweepStale(ttl)`).
- `modules/Asset/Domain/ValueObjects/FileValidationInput.php` — path-lane input VO {localPath, declaredSizeBytes, declaredChecksum, declaredContentType, extension}.
- `AssetValidatorInterface::checkTransportFile()` + `validateContentFile()` (BasicAssetValidator: shared comparison core; `hash_file`/`filesize`/bounded magic probe).
- `modules/Asset/Presentation/Commands/AssetSweepTempFilesCommand.php` (`asset:sweep-temp-files`) + hourly entry in app/Config/Tasks.php.
- `StorageSizeCapExceededException extends StorageAdapterException` (typed in-flight/pre-download cap) + `StorageAdapterException::sizeCapExceeded()` / `::materializationLimit()` factories.

Changed:
- `S3SigV4Adapter` — `localReadablePath` = HEAD-first guard + streamed materialization + workspace registration; `readToStream`; `releaseLocalPath` unregisters.
- `LocalFilesystemAdapter` — `readToStream` (chunked 64KB copy with cap; missing ⇒ `missingObject`).
- `CompleteUploadSession` (direct lane) — bounded materialize + `checkTransportFile` + `finally` release (replaces the :202 `get()`); the HEAD size gate and the seal step unchanged.
- `ProcessUploadSession` — ONE materialization across scan + validated stages (`validateContentFile`), `finally` widened over both.
- `DownloadsController` — `readToStream` with the `PROXIED_MAX_BYTES` in-flight cap into `php://temp`; guard message unchanged; typed cap exception ⇒ the guard error view, other storage failures ⇒ the 404 read error.
- `tests/feature/Modules/Delivery/ProxiedStreamSizeGuardTest.php` — the spy gains the streaming seam; the in-bounds lane's read-count assertion migrates get()→readToStream (the invariant STRENGTHENS: reads happen ONLY through the capped seam); NEW indeterminate-size lane (sizeBytes null + oversized object ⇒ cap aborts ⇒ same guard view).

## 3. Tests (TDD, RED via CI first)

- `tests/unit/Modules/Asset/S3StreamingReadTest.php` — adapter+fake transport: readToStream 200/404/500 mappings; bytes-on-disk == scripted body; the streaming seam used (`send()` never on the read path); in-flight cap abort ⇒ `StorageSizeCapExceededException`; LocalFilesystemAdapter readToStream: chunked copy fidelity, cap abort, missing ⇒ `missingObject`.
- `tests/unit/Modules/Asset/S3BoundedMaterializationTest.php` — localReadablePath: HEAD guard refuses over-bound with ZERO stream calls; streamed temp file content matches; transfer failure ⇒ NO `fm-s3-*` residue (finally-cleanup); concurrency cap (default 4: the 5th outstanding throws `materializationLimit`; release ⇒ next succeeds); `TemporaryWorkspace::sweepStale` removes only stale `fm-s3-*` (fresh + foreign survive).
- `tests/unit/Modules/Asset/ValidatorFileLanesTest.php` — checkTransportFile: pass/empty/ceiling/declared-size-mismatch/declared-checksum-mismatch with violation strings EXACTLY equal to the bytes lanes on the same material (drift-lock); validateContentFile: ttf/otf/woff2/zip/webp/txt pass lanes with pass facts (checksum/size/mime/extension) equal to the bytes lanes; wrong-magic fail; empty fail.
- `tests/integration/Modules/Asset/StreamingProcessingTest.php` — full lifecycle (Initiate→Complete→Process) over a spy local adapter: `get()` NEVER called end-to-end; ONE `localReadablePath` per process run (scan + validated share it); `releaseLocalPath` called on success AND on the scanner-reject throw path (finally); version facts (measured checksum/size/mime) equal to the bytes-lane expectations (CF-01 semantics preserved); scanner failure leaves the session rejected, never ready.
- `tests/feature/Modules/Delivery/ProxiedStreamSizeGuardTest.php` — updated in-bounds lane (readToStream == 1, get() == 0, body delivered) + the NEW indeterminate-size cap-abort lane (same guard view, no unbounded read).

RED predictions: the new lanes error on absent methods/classes (`Call to undefined method readToStream()` on the production adapters, `Class "FileValidationInput"/"TemporaryWorkspace" not found`, `Call to undefined method checkTransportFile()`) — the test-only doubles that already declare `readToStream` stay loadable; CI captures the RED first-hand (the F01/S3-M02 precedent: predicted failures, never surprise failures).

## 4. Execution venue

CI sole executor (local PHP unavailable). RED = tests-only commit; GREEN = implementation commit (all 13 interface implementers + the 2 transport implementers in ONE commit — the interface extension is atomic); CI-feedback rounds as diagnosed; then closure ledger + audit §13.

## 5. Boundaries

- Interface extension is S3-M03's OWN sanctioned scope (S3-M01's acceptance note reserved it); `presign*`/copy/put/get signatures untouched.
- Zero schema paths (PK/FK audit N/A; migrations:gate manifest unchanged); HARN-01..08 production surfaces untouched (git-diff proof; the HarnessDrillCommandTest double gains ONLY the new interface method — the harness production code itself is byte-identical); ADR-0037 lanes stay green; no composer changes; no production credentials.
- The upload-URL reuse hazard, metadata-aware promotion (AST-S3-02), the durable-retry/reconciliation layer (AST-S3-07) stay out of scope — S3-M04/S3-M09's lanes.
- DownloadsController keeps the post-read `strlen` defense-in-depth (now unreachable by construction — retained deliberately; removal is a separately-reviewed change).
