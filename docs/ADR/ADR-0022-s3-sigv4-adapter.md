# ADR-0022 — Real AWS S3 storage adapter (pure-PHP SigV4, no AWS SDK)

- **Status**: ACCEPTED (2026-12-22, session 15; owner decision
  "Asset Storage: Storage provider: AWS S3" confirmed as a project
  requirement; supersedes the ADR-0007 TBD posture for the provider
  choice — the `ObjectStorageInterface`/`S3PresignedAdapterInterface`
  seam itself is unchanged and remains the abstraction)
- **Context**: ADR-0007 defined the storage seam with
  `LocalFilesystemAdapter` default and `S3SigV4UnavailableAdapter` as
  the fail-closed stand-in; the hard project rule "composer.json
  untouched" forbids adding the AWS SDK.

## Decision

1. **Adapter**: `Modules\Asset\Infrastructure\Adapters\Storage\S3SigV4Adapter`
   implements the frozen `S3PresignedAdapterInterface` (which extends
   `StorageAdapterInterface`) — put/get/exists/delete/copy/
   localReadablePath/presign/presignUpload/presignDownload. The
   stand-in `S3SigV4UnavailableAdapter` remains as the contract-drift
   catcher for the seam.
2. **Signing**: pure-PHP `S3SigV4Signer` (AWS Signature Version 4 —
   canonical request, string-to-sign, derived signing key; header auth
   for server-side operations, query-string auth for presigned URLs).
   Correctness evidence: cross-implementation vector check — canonical
   request + signature hex asserted against an INDEPENDENT Python
   implementation (`scripts/gen_sigv4_vectors.py`) plus the universal
   empty-payload SHA-256 (`S3SigV4SignerVectorTest`). The vector check
   caught a real canonical-request defect (double newline between the
   headers block and the signed-headers line) on its first run.
3. **Security posture**: keys validated against the server-minted key
   SHAPE before any URL; every operation carries `x-amz-content-sha256`
   (tamper-visible); STR-003 presigned upload URLs bind key + method +
   content-type + TTL (`X-Amz-SignedHeaders=content-type;host`); 403
   answers fail closed (`StorageAdapterException`), never treated as
   missing/success; transport = injectable `S3HttpTransport` seam
   (production cURL: TLS verification ON, timeouts, no redirects).
4. **Configuration** (names only, values from environment; mandatory
   missing ⇒ `StorageAdapterException` at construction = fail-closed):
   `asset.s3.bucket`, `asset.s3.region`, `asset.s3.accessKeyId`,
   `asset.s3.secretAccessKey`; optional `asset.s3.endpoint`,
   `asset.s3.pathStyle`, `asset.s3.useHttp`.
5. **Selection + posture guard**: `AdapterSelection` reads
   `asset.storageAdapter=local|s3` with raw-env resolution (works at
   the spark entry before module registration); `Services::register()`
   binds the selected class (construction protocol: `fromEnvironment()`
   when present); `ProductionPostureGuard` treats the env-selected S3
   adapter as SAFE — `FONTMARKET_ACK_UNSAFE_POSTURE` stops being
   required the day `asset.storageAdapter=s3` is set (the flag's
   documented removal becomes mechanical, not manual).
6. **Multipart (STR-005) stays open**: large-file multipart upload +
  lifecycle cleanup of incomplete uploads remains a documented
  future seam concern (NEEDS_REVIEW in the interface contract); the
  MVP object sizes flow through the single-request operations.

## Consequences / risks

- CI lanes are MOCK (scripted transport) — request/response contracts
  only. Verification against real AWS S3 (credentials, bucket policy,
  Block Public Access, IAM least privilege, endpoint reachability) is
  owner-side work (EXTERNAL-INTEGRATION-PLAN.md).
- Bucket/region are non-secrets; the key pair is secret-manager owned
  (credential register). Owner must set the bucket posture (private
  + Block Public Access) — application code cannot enforce it.
