# ASSET-S3 REA-MAP — Reverse-Engineering Map (audit 2026-12-27, HEAD `09ce5c8`)

Structural inventory + call-graph anchors for the Asset/Delivery object-storage surface the direct-upload migration touches. Companion to `ASSET-S3-AUDIT.md` (findings + verdicts live there).

## 1. Module inventory (repo-wide, 14 domain modules)

| Module | Role | Key surfaces for this migration |
| --- | --- | --- |
| **Asset** | upload/inspection/promotion/storage | all of §2 below |
| **Delivery** | buyer grants + download stream | `RequestDownload`, `RedeemGrant`, `DownloadsController`, `SettingsBackedDeliveryPolicy`, `ExpireGrantsCommand` |
| Catalog | products/publish/moderation/specimen beacon | `SpecimenController` (analytics only), product/version rows |
| License | templates/snapshots/entitlements | `EntitlementQuery` (authorizeDownload seam), `IssueEntitlementsForOrder` |
| Cart / Payment / Finance / Creator / Engagement / Identity / Notification / Analytics / Settings | adjacent frozen flows | outbox pattern reference (S3-M09), actor context, audit writer |

## 2. Asset module seam map

```
Presentation
  CreatorAssetsController            /creator/assets[ /upload | /upload-intents | sessions/{id}/complete ]
Application
  InitiateUploadSession  ── (no presign) ──► AssetUploadSession::initiate(ObjectKey::forStaging(OpaqueId))
  CompleteUploadSession  ── file_get_contents ──► StorageAdapterInterface::put(staging, string, octet-stream)
                                            ──► BasicAssetValidator::checkTransport(size/sha vs declared)
                                            ──► AssetVersion::uploaded(stagingKey) + outbox + audit (1 tx)
  ProcessUploadSession   ── advancePair(CAS) quarantined→scanning→validated
                       ── ScannerInterface::scan(ScanSubject{localReadablePath()})   [AST-DC-04 release]
                       ── BasicAssetValidator::validateContent(full-body get(): magic/fourcc/mime)
                       ── promote: ObjectKey::forFinal(class, OpaqueId) → copy() [metadata-blind]
                                  → promoteKey(validated contentType) → ready + outbox + audit
                                  → deleteQuietly(staging)  [best-effort]
  PurgeExpiredUploadSessions ─ conditional row delete → best-effort byte delete → audit
  RequestAssetDownload (seam, unrouted) ─ EntitlementQueryInterface → presign(GET, 300s) → audit
  AttachProductAsset ─ product/asset/version pin (role vocabulary; NOT authorization)
Domain
  AssetVisibility(public|private-master|quarantine-staging|derived) · UploadStatus machine
  UploadTransitions + TransitionGuard · AssetUploadSession/Asset/AssetVersion/AssetScanResult
  ObjectKey(forStaging/forFinal) · ValidationInput/Result · ScanSubject/Outcome
Infrastructure
  Storage: StorageAdapterInterface (put/get/exists/delete/copy/localReadablePath/releaseLocalPath/sizeBytes/presign)
            S3PresignedAdapterInterface (presignUpload/presignDownload — implemented, UNWIRED)
            S3SigV4Adapter + S3SigV4Signer + CurlS3HttpTransport (string body)
            LocalFilesystemAdapter (dev default) · S3SigV4UnavailableAdapter · S3Endpoint (HARN-08 canonical)
  Validation: BasicAssetValidator (strlen/hash over full bytes)
  Scanning: NoopAssetScanner (CI) · ClamdAssetScanner (INSTREAM; protocol-mock-tested)
  Config: AdapterSelection (env) · AssetRules (FORMATS magic table, KINDS, MAX_UPLOAD_BYTES 256MiB, TTL 24h)
Database
  2026-12-18-030000_CreateAssetTables (5 tables; PK/FK audit in ASSET-S3-AUDIT §4)
  2026-12-23-092000_AddMissingForeignKeys (DB-FK-001/002; orphan preflight)
Delivery (buyer side)
  RequestDownload ─ entitlement denials recorded first → grant row (mode+expiry; NEVER URL) + outbox (1 tx)
                 ─ presign(GET, live TTL 30..3600) or proxied
  RedeemGrant    ─ lazy expiry → atomic markRedeemed (DEL-001) → RedeemedDownload{fontmarket-<ref>.bin}
  DownloadsController::stream ─ sizeBytes HEAD guard → full get() → attachment (generic filename)
Migrations (Delivery)
  2026-12-18-100000_CreateDeliveryTables · 2026-12-25-083000_RedactPresignedGrantUrls (AST-DC-07)
```

## 3. Evidence-anchored gap map (finding → exact seam to change in a later batch)

| Finding | Frozen surface today | Future checkpoint |
| --- | --- | --- |
| AST-S3-01 | controller multipart + `file_get_contents` + string `put` | S3-M02 wires `presignUpload()` + HEAD verification |
| AST-S3-02 | `copy()` no directive; interface docblock mandates source MIME | S3-M04 `CopyObjectOptions` + SigV4 header coverage |
| AST-S3-03 | independent `asset_class`/`kind` validation | S3-M03/M07 server-side purpose→visibility policy |
| AST-S3-04 | staging re-PUT tolerated (PHP-gated) | S3-M02 seal-to-immutable key before processing |
| AST-S3-05/06 | string `get()`/`localReadablePath`/validator strlen+hash | S3-M03 `readToStream`/`downloadToFile` + path-based validation |
| AST-S3-07 | `deleteQuietly` + row-first purge | S3-M09 outbox-backed retry + reconciliation |
| AST-S3-08 | `fontmarket-<ref>.bin`; no presign response overrides | S3-M08 safe filename + signed-GET overrides |
| AST-S3-09 | no serving route for public/derived; client-side specimen only | S3-M06/M07 derivative + preview delivery |

## 4. Frozen boundaries (never touched by the migration)

HARN-01..08 harness surfaces; ADR-0007/0022/0037 decisions; payment/order/license/payout/entitlement rules; `StorageAdapterInterface` existing methods (extension only); PK/FK floors + `migrations:gate` manifest (unless a gated S3-M06/M09 migration follows the house discipline).
