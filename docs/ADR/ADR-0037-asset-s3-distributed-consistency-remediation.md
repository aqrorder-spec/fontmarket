# ADR-0037 — Asset–S3 Distributed Consistency remediation (batches A–C)

- **Status:** ACCEPTED (2026-12-25)
- **Date:** 2026-12-25
- **Baseline:** `main @ 831859d` (the P2-RR-07/08/09 closed tree; CI `51628333905`)
- **Plan:** `docs/plans/2026-12-25-asset-s3-distributed-consistency-remediation.md`
- **Context stream:** the audit release-gate interpretation in the financial follow-up
  instruction (RR-07..09) — "the Asset–S3 audit can continue as a separate audit
  stream" once the three P2 items closed (issues #2/#3/#4 closed with green evidence).

## Context

The Asset–S3 Distributed Consistency audit (REA at `831859d` over the
Asset/Delivery storage seams) found eight open findings (AST-DC-01..08) and a
ninth was discovered during remediation. The financial risk register was closed
at the baseline; this wave closes the storage/delivery consistency register.

## Decisions

1. **Upload-machine atomicity + fencing (AST-DC-02/08).** Every machine stage
   advances BOTH rows (session + mirrored version) inside ONE transaction
   through compare-and-set repository writes (`updateWhenStatus`: expected
   status in the WHERE, affected-rows === 1). A lost CAS surfaces a typed
   `UploadTransitionConflict` (distinct from `InvalidUploadState`: the edge may
   be legal for the ROW's current status — the in-memory view was stale). A
   crash mid-pair can no longer wedge the machine (the old non-atomic pair
   could leave session=quarantined/version=uploaded and a re-run asserted an
   invalid version edge forever). `CompleteUploadSession` enforces the session
   TTL window up front (expired = typed refusal, row untouched as purge
   material) and CAS-fences the completion: a purge racing mid-complete rolls
   the version insert back instead of silently committing an anchor-less row.
2. **Purge-with-bytes (AST-DC-01).** The STR-005 cleanup seam becomes a real
   scheduled job (`asset:purge-sessions`, hourly): expired pre-completion rows
   are deleted CONDITIONALLY (per-row `DELETE ... WHERE id AND status IN
   (initiated, uploading) AND expires_at < cutoff` — the complete-vs-purge race
   resolves in the WHERE clause, not in application code), the staged bytes
   are deleted WITH the row, and each purged session is audited
   (`asset.upload_session_purged`). Byte-delete failures are logged + counted,
   never thrown — the DB purge stands and the next sweep retries the bytes.
3. **Promotion owns its orphans (AST-DC-03).** A committed promotion deletes the
   staged quarantine object (its only DB anchor is gone with the ready row); a
   failed promotion deletes the FRESH final key it minted (referenced by no
   committed row; a retry mints a new key — STR-007 intact). Both best-effort:
   the durable outcome stands, failures log for the operator.
4. **Adapter-interpreted temp release (AST-DC-04).** `releaseLocalPath(path)`
   is additive on the storage seam: S3 unlinks exactly the temp files IT
   materialized (`fm-s3-` prefix inside the system temp dir); local adapters
   no-op (the path IS the live object). The scanner path is released in a
   finally — the caller must never `unlink()` on its own.
5. **Configured scheme honored + posture gate (AST-DC-05).** The cURL transport
   allows the explicitly-configured scheme (HTTP|HTTPS protocols; TLS peer +
   hostname verification and the no-redirect posture stay). The
   S3-compatible-gateway lane (ADR-0022 owner decision; LocalStack/MinIO per
   the external-integration plan) works locally, and production gains an
   ACK-able posture violation for `asset.s3.useHttp` (plaintext transport —
   never silent).
6. **Pre-read size guard (AST-DC-06).** `sizeBytes()` is additive on the storage
   seam (S3 HEAD + captured content-length; local stat; null = missing or
   indeterminate). The proxied stream checks the byte cap BEFORE `get()` —
   the old path loaded the whole object into RAM and only then compared
   `strlen()` (an oversized object OOM'd the worker before the guard fired).
   The post-read `strlen()` check stays as defense-in-depth for the
   indeterminate case.
7. **No presigned URLs at rest (AST-DC-07, audit-prompt DEL-002).** Grant rows
   carry delivery_mode + expires_at only; the URL returns to the buyer in
   `TemporaryAccess` (the redirect target) and is never persisted. A data-only,
   deliberately irreversible migration redacts historical values (down() is a
   documented no-op — a credential redaction must not be reconstructable).
8. **The latent route parse error (AST-DC-09 — discovered in batch C).**
   `AssetServicesProvider` shipped with a fatal PHP syntax error (a dropped
   `.` in the message concatenation) since its introduction; no test loaded the
   provider chain (the delivery feature lanes resolved use cases directly with
   fakes; the guest route lanes return before the service resolution), so the
   AUTHENTICATED buyer download request/stream routes would have fataled on
   the first real request. Repaired; the new authenticated feature lanes load
   the chain for the first time (and caught the malformed fixture object key
   on the same route). Lesson recorded: a route is not "covered" because its
   guest path is tested — the authenticated service-resolution chain must be
   exercised at least once.

## Consequences

- Additive seam growth only: `updateWhenStatus` (both upload repositories),
  `releaseLocalPath`, `sizeBytes` (storage adapter interface). No frozen-seam
  behavior changed; all five adapter implementors (real + test doubles)
  extended. One data-only migration (no DDL) — the migration-gate table
  manifest and the schema-contract fingerprints are untouched.
- The upload machine's writes are now all conditional (CAS) — concurrent
  workers, crashes, and the purge race all resolve to typed outcomes instead
  of stale overwrites or silent zero-row writes.
- Object hygiene: successful uploads no longer leak their staging object,
  failed promotions no longer leak the fresh final key, scans no longer leak
  temp files, and expired sessions no longer leak bytes at purge.
- Delivery posture: oversized proxied-stream requests are refused without
  reading the object; presigned URLs exist only in transit (buyer redirect)
  and never at rest.
- Explicitly UNPROVEN (owner-side, per the external-integration plan): live
  AWS S3 behavior (credentials, bucket policy, reachability) — the S3 lanes
  remain contract-scripted (mock transport); LocalStack/MinIO live-lane
  verification stays owner-run.
