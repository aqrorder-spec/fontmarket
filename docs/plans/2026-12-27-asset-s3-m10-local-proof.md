# Plan — ASSET-S3 Batch K: S3-M10 local S3 integration proof + the production-gap register

**Date:** 2026-12-27 · **Batch:** ASSET-S3-K · **Checkpoint:** S3-M10 of `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (§5 S3-M10)
**Baseline:** `dc87606` (S3-M09 closure; CI 52144221546 green)
**Addresses:** the work order's final milestone — the LOCAL S3-compatible integration proof with fake credentials + the production-gap register formalization.

## 1. Venue decision (the honest reading of "local MinIO/S3-compatible")

The work order names MinIO as the intended local venue. The REAL-MinIO lane is registry-blocked in CI exactly as HARN-09 is: the latest probe (run 52144221490 @ d927935) records `REGISTRY_ACCESS: denied` — the pinned `quay.io/minio/*` images are not anonymously pullable, and no `QUAY_USERNAME`/`QUAY_TOKEN` repository secrets exist. The live-MinIO matrix therefore remains the OWNER-side HARN-09 lane (register PG-S3-06); this batch NEVER claims it.

The venue this batch delivers is a **LOCAL S3-COMPATIBLE REFERENCE SERVER** — a standalone pure-PHP server (the PHP built-in server) that speaks the S3 REST protocol the adapter actually emits and **VERIFIES the AWS SigV4 signatures independently** (its own canonicalization from the AWS spec, deliberately NOT the S3SigV4Signer's code): Authorization-header auth (PUT/GET/HEAD/DELETE/COPY) + presigned query auth (X-Amz-*, UNSIGNED-PAYLOAD, the response-* overrides inside the signed canonical query). The proof then exercises the REAL `S3SigV4Adapter` over the REAL `CurlS3HttpTransport` (real cURL, real HTTP, real loopback wire) with FAKE credentials — a strictly stronger proof than the scripted-transport contract tests, and the strongest venue available agent-side.

## 2. Spec (invariants after this batch)

1. **The protocol lanes (work order §5 S3-M10 checklist):** signed PUT (header auth) → HEAD/sizeBytes + checksum (the AST-DC-06 HEAD seam over real HTTP) → copy with metadata replacement (the M04 REPLACE directive) → presigned GET with response overrides (the M08 `response-*` on the real wire, signature-covered) → presigned PUT (the M02 direct-upload shape, required Content-Type bound) → delete + the durable retry (a forced server-side 500 on ONE delete → the adapter's failure → the M09 ledger capture → the next processor run closes the row: the full M09 semantics over real HTTP).
2. **Tamper evidence on the real wire:** a corrupted presigned signature → 403; a modified `response-content-disposition` value → 403 (the override is INSIDE the signed canonical query).
3. **The reference server's verification is independent:** no shared code with S3SigV4Signer — the whole point of the proof. It verifies the payload hash (x-amz-content-sha256 vs the actual body) for header-auth requests, the canonical headers from the ACTUAL wire values, and the presigned canonical query EXCLUDING X-Amz-Signature.
4. **Fake credentials only** (`fontmarket-proof-*` literals in the test, passed to the server via the spawn environment); no production credential is requested or used; no production write; no deployment (the acceptance checklist).
5. **The evidence manifest (`build/s3-local-proof/`):** runtime facts (PHP version, server identity + version, endpoint, OS), the commands + exit codes, the lane log, the artifacts list — always-on, fail-closed after evidence is written; uploaded as the CI artifact.
6. **The regression half:** the proof workflow (a dedicated, path-filtered `asset-s3-local-proof.yml`) re-runs the FULL `--testsuite Tests` suite (Asset/Delivery + the harness unit regression lanes) with the same scaffolding as ci.yml, so the M10 evidence is self-contained; the concurrent ci.yml/harn09 runs on the same commit are recorded in the closure.
7. **The production-gap register:** audit §7 (PG-S3-01..10) IS the register — all `PENDING_PRODUCTION_VERIFICATION`, never falsely passed; PG-S3-02 (the real-bucket drill) is NOT closed by the local proof (agent-side compatibility ≠ the owner's AWS drill); PG-S3-06 (the MinIO runtime venue) cross-references the HARN-09 registry blocker. Zero schema paths (no migrations; the migrations:gate manifest unchanged; PK/FK audit N/A).

## 3. Surface

New (test-side only, zero production code): `tests/integration/Modules/Asset/LocalS3ProofTest.php`; `tests/_support/Asset/S3/local-s3-reference-server.php` (the standalone router); `tests/_support/Asset/S3/LocalS3ServerProcess.php` (the spawner: free-port pick, env-passed config, readiness probe, teardown); `.github/workflows/asset-s3-local-proof.yml`; the plan doc. Changed: `docs/PROGRESS.md`/`MEMORY.md`/`SDD_LEDGER.md` + the audit §20 closure (the closure batch). ci.yml's PHP extension list gains `curl` (additive — the proof lanes run inside testsuite Tests in the main lane too).

## 4. Tests (TDD, RED via CI first)

RED = the lanes + the workflow WITHOUT the server implementation (the predicted absence shape: the suite errors on the missing LocalS3ServerProcess at setUpBeforeClass, connection-refused). GREEN = the router + spawner; the predicted feedback surfaces: the built-in server's per-request script semantics (the file-backed object store), the Host header signature binding, the canonical query rebuild (X-Amz-Signature excluded), the response-* override round-trip.

## 5. Boundaries

HARN-01..08 untouched (the harness workflow/compose/commands are not modified; the new workflow is separate). Zero composer changes; zero production credentials; the real-MinIO/real-AWS items stay owner-side register items — never agent-claimed.
