# Plan — ASSET-S3 Batch H: S3-M07 CDN/CORS preview delivery

**Date:** 2026-12-27 · **Batch:** ASSET-S3-H · **Checkpoint:** S3-M07 of `docs/audit/ASSET-S3/ASSET-S3-DIRECT-MIGRATION-AGENT-INSTRUCTIONS.md` (§5 S3-M07)
**Baseline:** `4a71272` (S3-M06 closure; CI `52126163110` green, verified first-hand via the GitHub API)
**Addresses:** AST-S3-03 (P1 — the cross-field visibility policy) + the AST-S3-09 delivery half.

## 1. Spec (invariants after this batch)

1. **AST-S3-03 closes at the intent boundary:** `AssetRules::KIND_FINAL_CLASSES` — ONE server-side map from the trusted `kind` to the allowed final classes: the private kinds (font-file, source-bundle, buyer-download, readme, license-attachment) may ONLY be `private-master`; the display kinds (cover, preview-image, gallery-image, marketing-asset) may be `public` or `derived`. `InitiateUploadSession` enforces the map up front: unknown kind or class-outside-the-kind's-allowlist → `InvalidArgumentException` — the paid-master-as-public combination can no longer be INTENTED (fail closed). Existing valid lanes keep passing (every prior test uses valid combinations — verified by grep).
2. **The preview route is a PUBLIC allowlisted surface:** `GET /preview/{opaqueId}.woff2` resolves ONLY the `asset_preview_derivatives` table — a row whose `object_key` is exactly `derived/{opaqueId}.woff2` AND whose status is `generated`. A master, a source ZIP, a quarantined object, an unavailable/disabled row, or an unknown id resolves to NOTHING — the allowlist is structural (the derivative ledger), not a prefix check. Fail-closed 404 everywhere else.
3. **The delivery headers are the policy:** `Content-Type: font/woff2` (PREVIEW_DELIVERY_MIME), `Content-Length` (the streamed byte count), `Cache-Control: public, max-age=31536000, immutable` (the work order §3.4: immutable long cache ONLY for immutable content-addressed public derivatives — the master's private posture from M04 is untouched), and CORS: `Access-Control-Allow-Origin` echoes the request Origin ONLY when the origin is in the configured allowlist (`PreviewDeliveryPolicy::fromEnvironment()` reading `ASSET.PREVIEW_CORS_ORIGINS`, comma-separated, default EMPTY = deny cross-origin — the owner configures the storefront/CDN origins; no wildcard by default). No credentials, no `Access-Control-Allow-Credentials`.
4. **The bytes stream through the bounded seam:** `readToStream` into a bounded `php://temp` (the M03 pattern, cap = `MAX_PREVIEW_BYTES`) — never a whole-body unbounded string; a missing/oversized object is a 404/guard refusal, never a crash.
5. **CDN topology (work order §3.3):** preserved Cloudflare direction, Option B default (separate private-master vs preview origin posture) — DOCUMENTED here + the audit ledger; the topology CHANGE itself is the owner's approval gate (never agent-side). No frontend credentials.
6. HARN-01..08 untouched; ZERO schema paths this batch (PK/FK audit N/A); no composer changes; no production credentials.

## 2. Surface

New: `PreviewDeliveryPolicy` VO (origins + cacheControl + mime + `originAllowed` + `fromEnvironment`), `PreviewController::serve(string $opaqueId)` (thin HTTP shell over the shared storage seam + the derivative repo), the route (public group, no session filter — browser @font-face is anonymous; the allowlist IS the authorization). Changed: `AssetRules` (the kind map + the four preview constants — NEEDS_REVIEW posture), `InitiateUploadSession` (the cross-field gate), the repo interface + real + fake (`findByObjectKey`), `modules/Asset/Config/Routes.php` (the public preview group).

## 3. Tests (TDD, RED via CI first)

- `tests/unit/Modules/Asset/CrossFieldPolicyTest.php` — the AST-S3-03 map lanes: every valid (kind, class) pair initiates; `font-file`+`public`/`derived`, `source-bundle`+`derived`, `cover`+`private-master`, an unknown kind, and a display kind with a private class all reject with the fail-closed wording.
- `tests/unit/Modules/Asset/PreviewDeliveryPolicyTest.php` — the VO: empty allowlist denies every origin; the configured allowlist echoes exactly the allowed origins (comma-separated parse); no Origin → no header decision.
- `tests/feature/Modules/Asset/PreviewDeliveryTest.php` — the route lanes: an approved generated derivative answers 200 with `font/woff2` + the immutable cache header + the exact bytes + Content-Length; the allowed-origin request (env-configured allowlist) gets the ACAO echo; a disallowed origin gets NO ACAO header; no-Origin gets none; unknown id → 404; an unavailable row → 404; a disabled row → 404; a MASTER-shaped id (a valid opaque id that matches no derivative row) → 404 — the master is structurally unresolvable through the preview path.
- RED predictions: class-absent fatals (PreviewDeliveryPolicy) + the missing-route 404s (the preview route does not exist — `get()` returns 404) + the invalid-combo lanes FAILING as "no exception thrown" (the current command accepts any combo).

## 4. Execution venue

CI sole executor. RED = tests-only; GREEN = the map + the gate + the VO + the controller + the route + the repo extension (interface + real + fake atomically) in ONE commit; CI-feedback rounds as diagnosed; then the closure ledger.

## 5. Boundaries

- Zero schema paths (the derivative table from M06 is the allowlist — no new columns); the S3-M08 buyer filename/response-overrides lane is untouched; the real-CDN topology (Cloudflare/origin rules, real CORS at the CDN) is the owner register's `PENDING_PRODUCTION_VERIFICATION` item — the agent-side lanes prove the SERVER contract only.
- Frontend/VLM/reference-image comparison: N/A (no UI surface this batch). Scale/measurement: N/A (a public read route with a bounded stream — no hot-path change).
