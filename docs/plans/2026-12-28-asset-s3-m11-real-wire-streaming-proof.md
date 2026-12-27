# Plan — ASSET-S3 Batch L: S3-M11 real-wire streaming proof (`readToStream()`/`sendToStream()`)

**Date:** 2026-12-28 · **Batch:** ASSET-S3-L · **Checkpoint:** S3-M11 of `docs/audit/ASSET-S3/ASSET-S3-REAUDIT-REMEDIATION-M11-M15.md` (§4)
**Baseline:** the S3-M10 closure `b10e0da` (CI 52149551704 green; implementation baseline `497e646c` per the work order §2.1 — verified HEAD == baseline documentation commit, zero drift)
**Addresses:** the re-audit's M11 finding — the streaming transport lane (`readToStream()` → `sendToStream()`) was never proven over a real wire, and the streaming path still mounts `CURLOPT_POSTFIELDS` unconditionally (the M10 HEAD-posture fix landed only in `send()`).

## 1. The finding (first-hand, file:line)

`modules/Asset/Infrastructure/Adapters/Storage/CurlS3HttpTransport.php:200` — `sendToStream()` sets `CURLOPT_POSTFIELDS => $body` in the option array with NO empty-body guard, while `send()` (the M10 fix, lines 88–94) guards `if ($body !== '')` and adds `CURLOPT_NOBODY` for HEAD. Consequences:

1. **The wire posture:** a GET with an empty body (every `readToStream()`) rides cURL's POSTFIELDS posture — the request carries a body-shaped `Content-Length: 0` header (the exact defect class M10 exposed on HEAD: "POSTFIELDS — even an EMPTY string — flips cURL into POST-shaped expectations").
2. **The proof gap:** S3-M10 proved `exists()`/`sizeBytes()`/`get()` (all through `send()`) on the real wire; the streaming seam `readToStream()` — the AST-S3-05 whole lane (bounded bytes, typed cap abort, caller-owned destination, partial-transfer refusal) — has ONLY scripted-transport (mock) evidence from S3-M03. Mocks prove unit contracts; real-wire claims need the real local HTTP venue.

## 2. Spec (invariants after this batch)

1. **Exact transfer:** `readToStream()` over `S3SigV4Adapter` + real `CurlS3HttpTransport` + the local SigV4-verifying reference server writes the EXACT object bytes into the caller's destination (byte-for-byte + SHA-256 equal).
2. **Empty-body GET posture:** the streaming GET never mounts POSTFIELDS for an empty body — the recorded wire request carries NO `Content-Length` and NO body bytes (the server-side request journal is the evidence).
3. **Response-header capture:** the transport envelope preserves the real answer's headers (`content-length`, `content-type`, `etag`) per the S3HttpTransport contract ("the returned envelope carries the STATUS and the captured headers with an EMPTY body").
4. **Missing object fails closed:** a GET for an absent key surfaces the typed `StorageAdapterException::missingObject` (never a fabricated success, never a silent empty write).
5. **In-flight byte cap:** an object larger than the cap aborts the transfer — typed `StorageSizeCapExceededException` — and FEWER than the object's bytes reach the destination (the transfer actually stopped).
6. **Caller-owned destination:** the transport NEVER closes the caller's stream (still writable after the call; one clean close by the caller).
7. **Destination write failure fails loud:** a dead/read-only destination aborts the transfer with an explicit typed failure — never a false success.
8. **Partial transfer is never success:** a server that sends only part of the announced `Content-Length` (the deterministic truncate-next-GET control) produces curl 18 → the typed transport-failure path; the repeat read succeeds (the flag fires once).
9. **No signature/signing changes:** request signing, canonical request, payload hash — untouched. Zero production behavior changes beyond the posture fix. Zero schema paths (PK/FK audit N/A).

## 3. Surface

**Production code (1 file, the minimum fix):** `CurlS3HttpTransport::sendToStream()` — the M10-posture parity: `CURLOPT_POSTFIELDS` only when `$body !== ''`, `CURLOPT_NOBODY` for HEAD. Nothing else moves (TLS verification, timeouts, no-redirect, write callback, cap accounting, header capture stay exactly as designed in S3-M03).

**Test venue (bounded extension of the M10 server, per the work order §4.2's "perluas server test secara terbatas"):** `tests/_support/Asset/S3/local-s3-reference-server.php` gains (a) a request-posture journal (JSON-lines file via spawn env; records method/uri/content-length/body-bytes — NEVER authorization headers or any credential-shaped value) and (b) a truncate-next-GET flag (full `Content-Length` header, half the bytes → curl 18). `LocalS3ServerProcess` gains `truncateNextGet()` + `recordedRequests()` + the two spawn-env paths + teardown; server identity version bumps to `1.1.0-s3-m11`.

**Proof lanes (8):** appended to `tests/integration/Modules/Asset/LocalS3ProofTest.php` (the real-wire venue stays ONE file — the workflow `asset-s3-local-proof.yml` path filter already covers it; no workflow change needed).

**Docs:** this plan; the closure batch (audit §21 + PROGRESS/SDD/MEMORY rows).

## 4. Tests (TDD, RED via CI first)

RED = the 8 lanes + the venue extensions WITHOUT the transport fix. The predicted RED shape: the posture lane (`testReadToStreamDoesNotSendPostFieldsForEmptyGetBody`) fails on the recorded journal (`content_length` present on the wire) — the streaming defect exposed first-hand. The other 7 lanes are gap-coverage: they may pass on arrival (behavior that already held, previously mock-only — now proven on the real wire); any that fail expose additional real defects and get fixed in-batch with the CI run as evidence. GREEN = the `sendToStream()` posture fix; regression = the full `--testsuite Tests` (Asset/Delivery + harness lanes) in both ci.yml and asset-s3-local-proof.yml, plus the HARN-09 concurrent run on the same commit.

## 5. Boundaries (the work order §2.2 frozen areas — honored)

HARN-01..08 surfaces untouched; upload session state machine / CAS transitions untouched; immutable ready assets, opaque keys, quarantine/private-master/derived separation, entitlement-before-download, the no-presigned-URL-in-DB rule, outbox/audit transactional boundaries — all untouched (the fix is transport-posture parity inside the already-frozen seam). No refactor, no storage-adapter replacement, no composer change, no production credentials (fake `fontmarket-proof-*` only), no production writes, no CDN/config changes, no migration. PG-S3-02 stays `PENDING_PRODUCTION_VERIFICATION` — this proof is the strongest AGENT-side venue, never the owner's AWS drill.
