# Plan — ASSET-S3 Batch I: S3-M08 buyer download metadata + filename

**Date:** 2026-12-27 · **Batch:** ASSET-S3-I · **Checkpoint:** S3-M08 of `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (§5 S3-M08)
**Baseline:** `92abc84` (S3-M07 closure; CI green, verified first-hand via the GitHub API)
**Addresses:** AST-S3-08 (P2) — the generic `fontmarket-<grantref>.bin` buyer filename + the signed GET without response Content-Disposition.

## 1. Spec (invariants after this batch)

1. **The buyer filename is derived from TRUSTED metadata and normalized server-side (T-S3-027):** `DownloadFilenamePolicy` (Delivery Domain VO) — the base from the product's `display_name` (the new trusted `ProductTitleQueryInterface`, joined asset_versions → product_assets → products) or, when absent, `fontmarket-asset-<versionId>`; the extension from the version's object key. Normalization: NUL/CR/LF/control chars, path separators (`/ \ ..`), quotes and header-injection vectors stripped; the character set collapses to `[A-Za-z0-9._-]`; length-capped; the ASCII-safe subset (the work order's "standards-compliant Unicode encoding" is satisfied by ASCII — documented). Malicious titles (`../../passwd\nX:`) normalize to flat safe tokens; the EMPTY result falls back to the server value. The filename NEVER reaches an HTTP header un-encoded — the disposition value is built by the response layer with the policy's already-safe token.
2. **The proxied lane's disposition uses the same policy:** `RedeemGrant` replaces `sprintf('fontmarket-%s.bin', $grantRef)` with the policy (the existing attachment header keeps working — now with the meaningful name).
3. **The PRESIGNED lane gains the response overrides (AST-S3-08's signed-GET half):** `S3PresignedAdapterInterface::presignDownload(objectKey, ttl, ?array $responseOverrides = null)` — the additive optional param; the overrides ride as SIGNED S3 query params (`response-content-disposition=attachment; filename=...`, `response-content-type=<validated version MIME>`, `response-cache-control=private, max-age=0, must-revalidate`) — the SigV4 canonical querystring covers them (tampering changes the signature). `RequestDownload` uses the presign-download seam with the overrides when the adapter implements `S3PresignedAdapterInterface`; the proxied fallback keeps the frozen `presign()` path unchanged (the controller sets the same headers there).
4. **Entitlement-before-signing, short TTL, no URL persistence, redaction — ALL frozen lanes stay green:** the grant/redaction/redemption contracts (CF-06..CF-08 + the AST-DC-07 redaction) are untouched; the overrides only attach metadata to the already-entitled issuance.
5. HARN-01..08 untouched; zero schema paths (the title query reads existing tables — PK/FK audit N/A); no composer changes; no production credentials.

## 2. Surface

New: `DownloadFilenamePolicy` VO; `ProductTitleQueryInterface` + `DatabaseProductTitleQuery` (+ a `NullProductTitleQuery` default for the non-DI constructions). Changed: `RedeemGrant` (the policy + the optional title-query constructor param, default null = the version-derived fallback — every existing construction stays compiling); `S3PresignedAdapterInterface::presignDownload` + `S3SigV4Adapter` + `S3SigV4UnavailableAdapter` + the presign test doubles (atomically); `S3SigV4Signer::presignedUrl(..., array $extraQuery = [])`; `RequestDownload` (the presign-capable branch + the overrides); the DatabaseProvider/Services wiring.

## 3. Tests (TDD, RED via CI first)

- `tests/unit/Modules/Delivery/DownloadFilenamePolicyTest.php` — the sanitization matrix (control chars, CR/LF header injection, path traversal, quotes, unicode, overlength, empty→fallback), the title-derived name, the version-derived fallback, the extension wiring.
- `tests/unit/Modules/Delivery/BuyerFilenameTest.php` — RedeemGrant with a fake versions + fake title query: the redeemed fileName carries the sanitized product name + the version extension; a malicious title normalizes; the no-title fallback (`fontmarket-asset-<id>.<ext>`); the grant redemption idempotence stays (the existing lanes own that).
- `tests/unit/Modules/Asset/PresignedResponseOverridesTest.php` — the real S3SigV4Adapter over the scripted transport: the presigned URL carries the response-content-disposition/-content-type/-cache-control params (URL-encoded, the filename inside); the canonical query covers them (a tampered override flips the signature — the signed-query proof); the options-less presignDownload stays byte-identical to the frozen form; RequestDownload's presign-capable branch issues the URL WITH the overrides (the integration lane over the fake presigning adapter).
- RED predictions: class-absent fatals (the policy + the title query interface) + the presignDownload arity error (the 3rd param unknown) + the filename lanes failing on the generic `fontmarket-<ref>.bin`.

## 4. Execution venue

CI sole executor. RED = tests-only; GREEN = the full atomic surface; CI-feedback rounds as diagnosed; then the closure ledger (audit §18 + PROGRESS/MEMORY/SDD_LEDGER).

## 5. Boundaries

The presigned URL is still ephemeral/redacted (no persistence); the S3-M09 reconciliation + the M10 proof stay their own lanes. Frontend/VLM: N/A. Scale/measurement: N/A (one extra query + one extra presign param set).
