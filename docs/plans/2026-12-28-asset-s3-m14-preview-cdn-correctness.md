# Plan — ASSET-S3 Batch O: S3-M14 preview CDN correctness (Vary: Origin + the cache-integration lanes)

**Date:** 2026-12-28 · **Batch:** ASSET-S3-O · **Checkpoint:** S3-M14 of `docs/audit/ASSET-S3/ASSET-S3-REAUDIT-REMEDIATION-M11-M15.md` (§7)
**Baseline:** the S3-M13 closure `d03114e` (CI 52164832279 + harn09 green)
**Addresses:** the re-audit's M14 finding — the preview controller decides CORS from the Origin allowlist, but the answer carries NO `Vary: Origin`: a shared cache (CDN/proxy) may serve Origin A's response (with A's ACAO) to Origin B — the cache-mixing of CORS decisions the work order names.

## 1. The design

1. **`Vary: Origin` on every servable preview answer (the merge-safe set):** the CORS decision depends on the request Origin whether the current origin is allowed or not — the response varies by Origin, period. The directive is MERGED with any existing Vary values (an upstream's `Accept-Encoding` stays; never clobbered) through the new `PreviewDeliveryPolicy::varyWithOrigin(?string $existingVary): string` (null → 'Origin'; existing values preserved; no duplicates).
2. **The cache-integration lane (not just controller unit shapes):** a Vary-aware shared-cache DOUBLE (standard cache semantics: a stored entry is reusable only when its `Vary` participants match the incoming request) runs over the REAL feature-harness requests: Origin A (allowed) then Origin B (allowed, different) through the same URI — B must receive ITS OWN answer, never A's cached one. The double doubles as the RED exposure: with the pre-fix server (no Vary) the URI-only cache key reuses A's entry for B — the exact cache-poisoning shape the finding names.
3. **The fail-closed refusals stay unpolluted:** a 404 answer carries NO CORS decision and NOT the immutable preview cache policy (sensitive errors are never publicly cached as immutable).
4. **The unchanged surfaces (the work order's §7.2 list):** the exact-match allowlist (no wildcard), no `Access-Control-Allow-Credentials` for the public preview, the preview route resolves ONLY generated derivative rows (no master fallback — structurally held since M07), `font/woff2`, the immutable cache ONLY for the content-addressed derivative (the master's private posture untouched), and PG-S3-03 (the real Cloudflare topology/CORS/cache + real browser font loading) stays the owner-side register item — the agent NEVER touches production CDN configuration.

## 2. Spec (invariants after this batch)

1. A servable preview answer carries `Vary` including `Origin`, MERGED with any existing Vary values (both present, no duplicates).
2. Two origins through a Vary-aware shared cache receive their OWN answers (A's ACAO never leaks to B).
3. An allowed origin echoes its EXACT origin; a disallowed or absent Origin gets NO ACAO (unchanged).
4. The 404 refusals carry no CORS decision and no immutable preview cache policy.
5. The preview policy never applies to the master (the private posture, S3-M04/M08, untouched — re-proven by the master-shaped structural 404).

## 3. Surface

**Domain:** `PreviewDeliveryPolicy::varyWithOrigin()` (the merge). **Presentation:** `PreviewController::serve()` sets the merged Vary (the existing CORS/cache/MIME posture untouched). **Tests:** the policy unit merge lanes + the feature lanes (the Vary presence for allowed AND disallowed origins, the cache-double lane, the unpolluted-404 lane). Zero schema paths (PK/FK audit N/A); no config/workflow changes; no CDN production changes.

## 4. Tests (TDD, RED via CI first)

RED = the merge lanes error on the missing policy method + the feature lanes fail on the missing Vary (and the cache-double lane fails by reusing A's entry for B — the poisoning shape). GREEN = the policy method + the controller wiring. Regression = the full suite (the M07 lanes stay green — the posture is additive).
