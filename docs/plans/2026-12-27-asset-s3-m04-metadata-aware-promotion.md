# Plan — ASSET-S3 Batch E: S3-M04 metadata-aware promotion

**Date:** 2026-12-27 · **Batch:** ASSET-S3-E · **Checkpoint:** S3-M04 of `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (§5 S3-M04)
**Baseline:** `5bbee3a` (S3-M03 closure; CI `52038449501` + harn09 `52038449494` green, verified first-hand via the GitHub API)
**Addresses:** AST-S3-02 (P1) — final object metadata may remain `application/octet-stream`.

## 1. Spec (invariants after this batch)

1. The storage seam's `copy()` gains an OPTIONAL metadata directive: `copy(string $sourceKey, string $targetKey, ?CopyObjectOptions $options = null)`. Without options: the FROZEN legacy contract (the target keeps the source object's metadata — the AWS CopyObject COPY default; the S3-M02 seal path calls copy options-less and is untouched). With `CopyObjectOptions::replace(...)`: the copy request carries `x-amz-metadata-directive: REPLACE` + every SET metadata header (`content-type` / `content-disposition` / `cache-control`) — T-S3-012.
2. SigV4 canonicalization covers EXACTLY the headers on the wire (T-S3-014): the new headers enter the SAME header map the signer already canonicalizes over (lowercased, sorted, listed in SignedHeaders) — no second parser, no drift between canonical request and wire request, for BOTH the options-less and the REPLACE forms.
3. Promotion (`ProcessUploadSession::promote()`) passes `CopyObjectOptions::replace(contentType: <validated MIME>, contentDisposition: 'attachment', cacheControl: 'private, max-age=0, must-revalidate')`. The validated MIME is the SAME expression the ready row persists (`$content->contentType ?? 'application/octet-stream'`, hoisted to ONE variable) — the DB row and the final S3 object agree BY CONSTRUCTION: the AST-S3-02 divergence is closed at the seam. Known formats are never left at the staging `application/octet-stream` (T-S3-013: `font/woff2`, `font/otf`, … — the validator's canonical table MIME).
4. Metadata policy constants live in `AssetRules` (`FINAL_OBJECT_DISPOSITION = 'attachment'` — nothing renders inline until an approved preview surface exists, S3-M06/M07 refine; `FINAL_OBJECT_CACHE_CONTROL = 'private, max-age=0, must-revalidate'` — the conservative private-master posture; immutable public-derivative caching is S3-M07's CDN decision, never the master default).
5. Promotion stays idempotent + CAS-fenced + fail-closed: a copy failure (S3 non-2xx) throws BEFORE the transaction begins — the session is NEVER marked ready, the version stays `validated`, and the retry mints a FRESH final key with the same REPLACE metadata (no mutable conflicts, STR-007 intact). "Ready only after successful promotion" is the existing STR-006 ordering, unchanged.
6. Local posture: `LocalFilesystemAdapter::copy()` accepts the options and stays byte-identical (a filesystem has no object-metadata store — the DB version row remains the metadata authority in the local posture; documented on the interface docblock). `S3SigV4UnavailableAdapter::copy()` stays fail-closed.
7. The frozen contracts stay green: CF-01..CF-10 + GUARD-A/B, SealedCompletion/capability lanes, the S3-M03 hygiene conversations (method sequences `['PUT','HEAD','GET','PUT','DELETE']` unchanged — only the promotion PUT gains headers), MysqlConcurrency, migrations:gate.

## 2. Surface

New:
- `modules/Asset/Infrastructure/Adapters/Storage/CopyObjectOptions.php` — readonly VO: `MetadataDirective $metadataDirective = COPY`, `?string $contentType`, `?string $contentDisposition`, `?string $cacheControl`; named constructor `replace(...)`; `metadataHeaders(): array` (lowercase header map, only the SET facts).
- `modules/Asset/Infrastructure/Adapters/Storage/MetadataDirective.php` — enum `{ case COPY; case REPLACE; }`.

Changed (the interface extension is ATOMIC across every implementer — the S3-M03 13-implementer lesson):
- `StorageAdapterInterface::copy()` — `?CopyObjectOptions $options = null` + the contract docblock replaces the "SHOULD keep the content type of the source object" wording (the audit's required interface-contract extension).
- `S3SigV4Adapter::copy()` — REPLACE: directive + metadataHeaders() into the signed header map.
- `LocalFilesystemAdapter::copy()` — param accepted (documented no-metadata-store semantics).
- `S3SigV4UnavailableAdapter::copy()` — param accepted, still throws.
- `ProcessUploadSession::promote()` — the REPLACE call + the hoisted single `$contentType` variable.
- `modules/Asset/Config/AssetRules.php` — the two policy constants.
- 12 test-double `copy()` signatures (delegating pass-through; imports added — the S3-M03 unqualified-reference fatal lesson): SealedCompletionTest, StreamingProcessingTest, ProxiedStreamSizeGuardTest, CountingStorageAdapter, FakeStorageAdapter(_support/Delivery), HarnessDrillTest ×3, PurgeExpiredUploadSessionsTest ×2, IssueUploadCapabilityTest, S3StreamingReadTest, HarnessDrillCommandTest.

Deliberately untouched: the S3-M02 seal copy (`CompleteUploadSession`) — quarantine-internal, options-less; `presign*`/`put`/`get` signatures; the SigV4 signer itself.

## 3. Tests (TDD, RED via CI first — PHP is unavailable in the sandbox)

- `tests/unit/Modules/Asset/S3CopyMetadataTest.php` — adapter + fake transport: REPLACE lane asserts the wire request carries directive + content-type + content-disposition + cache-control + copy-source (T-S3-012/013); the SignedHeaders segment of the Authorization header EQUALS the exact sorted list including every metadata header (T-S3-014 canonicalization proof); the legacy no-options lane keeps host + copy-source ONLY (no metadata headers; the frozen contract); partial-metadata REPLACE carries only the set headers; a local REPLACE copy stays byte-identical; a 500 copy answer still fails closed (`StorageAdapterException`).
- `tests/unit/Modules/Asset/PromotionMetadataTest.php` (the UploadObjectHygieneTest precedent — real adapter + scripted transport + fake repos, no DB) — the full lifecycle (Initiate→Complete→Process) over the REAL `S3SigV4Adapter` + scripted transport with a WOFF2 fixture (magic `774F3232`): the M03 conversation methods are unchanged; the promotion PUT (request #4) carries `font/woff2` + REPLACE + both policies; the ready version row's `contentType` EQUALS the copy request's content-type header (DB/S3 agreement — the AST-S3-02 net effect inverted); the copy-failure lane (copy answers 500) leaves the session NOT ready (validated) and the retry mints a FRESH final key (different copy URL) with the same metadata and reaches ready (idempotence/no-mutable-conflict).

RED predictions: both new files fatal at load (`Class "Modules\Asset\Infrastructure\Adapters\Storage\CopyObjectOptions" not found` / `MetadataDirective`) — predicted, never surprise; every other suite is untouched by the RED commit.

## 4. Execution venue

CI sole executor. RED = tests-only commit; GREEN = the interface + the options types + ALL implementers in ONE commit (atomic); CI-feedback rounds as diagnosed; then the closure ledger (audit §14 + PROGRESS/MEMORY/SDD_LEDGER).

## 5. Boundaries

- Zero schema paths — PK/FK audit N/A; `migrations:gate` manifest unchanged; HARN-01..08 production surfaces untouched (the drill doubles gain only the new optional parameter); no composer changes; no production credentials; mock-labeled transport lanes only (live S3 = owner-side, EXTERNAL-INTEGRATION-PLAN §2 / PG-S3-02 after M04/M08).
- The buyer filename + signed-GET response overrides stay S3-M08's lane (the object-level `attachment` here is the DEFAULT posture only); the safe package processor (S3-M05), preview derivative (S3-M06), CDN/CORS (S3-M07) follow their own checkpoints.
- Frontend/VLM/reference-image comparison: N/A (backend adapter/command surface). Scale/measurement: N/A — no hot-path change (the copy request gains ≤4 headers).
