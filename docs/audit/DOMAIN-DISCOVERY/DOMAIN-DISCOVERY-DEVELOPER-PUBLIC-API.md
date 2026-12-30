# Domain Discovery — Developer / Public API (register row D22)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 22) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

No Developer/Public API domain exists. There are **zero `/api/` route segments** across all 19 route files, zero API-key/PAT tables or migrations (`grep api_key|apikey|personal access` = 0 hits), no scope catalog, no OAuth2 surface, no `Idempotency-Key` HTTP header support, and no `X-RateLimit-Remaining` header anywhere. The only token infrastructure is Identity's single-use email-verify/reset tokens, and the only rate limiting is the shared per-IP+path token-bucket route filter — both adjacent primitives, neither an API-key domain. SSOT controls API-001..003 are entirely ABSENT. Audited SHA: **88d0ffd**.

## 2. Evidence searched

| Search / artifact | Scope | Result |
|---|---|---|
| `grep -rni "api_key\|apikey\|personal access" app/ modules/ --include=*.php` | whole tree | **0 hits** |
| `grep -rn "'api\|\"api\|api/v" modules/*/Config/Routes.php app/Config/Routes.php` | all route files | **0 /api/ segments** (app/Config/Routes.php read in full: healthz + 18 module includes + 404 override only) |
| `grep -rni "oauth" app/ modules/ --include=*.php` | whole tree | 16 hits — PayPal client-credentials only (modules/Payment/Infrastructure/Adapters/PayPal/PayPalOAuthToken.php) + Shield `noauth` filter false positives; no OAuth2 server/authorization-code flow |
| `grep -rni "Idempotency-Key" app/ modules/ --include=*.php` | whole tree | 6 hits, all internal Payment idempotency comments (e.g. modules/Payment/Infrastructure/Adapters/FakePaymentGateway.php:90, ProcessRefund.php:172) — no HTTP header contract |
| `grep -rni "X-RateLimit-Remaining\|Retry-After"` | whole tree | Only `Retry-After` in app/Common/Filter/RateLimitFilter.php:35,100 |
| Migrations | 48 files | No api_keys/pats/tokens-for-API table; `identity_tokens` (modules/Identity/Database/Migrations/2026-12-20-160000_CreateIdentityTokens.php) is `email_verify|password_reset` SHA-256 single-use only |
| Rate-limit wirings | modules/Identity/Config/Routes.php:23,27,31,35,51,75; modules/Checkout/Config/Routes.php:45,53; modules/Delivery/Config/Routes.php:48; modules/Catalog/Config/Routes.php:55; modules/Engagement/Config/Routes.php:53,59 | `ratelimit:10,60` / `20,60` / `30,60` per-IP+path token bucket (ADR-0020) — auth/abuse control, not per-token API quotas |
| SSOT | §8.1 items 2 (551-554), §9 row (665), §11 smoke #7 (718), §12 row 22 (747) | API-001..003 defined (heading again says API-001..004; only 001..003 have text) |
| Register CSV row D22; Wave C §2 | prior discovery | "Zero cross-cutting primitives beyond the auth spine"; "no api_key/token/quota table" |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owner | Why it is NOT the domain |
|---|---|---|---|
| Hashed single-use tokens (SHA-256 at rest, purpose-scoped, `consumed_at`-style consumption) | modules/Identity/Database/Migrations/2026-12-20-160000_CreateIdentityTokens.php:12-50 | Identity | Email-verify/reset only; no scopes, no expiry-management API, no revocation UI — but it is the in-repo hashing precedent for API-001 |
| Token-bucket rate limiter `ratelimit:capacity,window` per IP+lowercased-path, 429 + `Retry-After` | app/Common/Filter/RateLimitFilter.php:38-111 | shared kernel | IP-based abuse control (ADR-0020); API-003 requires per-token/IP sliding-window with `X-RateLimit-Remaining` — different keying, different headers |
| Session-backed RBAC spine (Shield + `Permissions` + `ActorContextFilter`) | app/Common/Authorization/Permissions.php:14-135; app/Common/Filter/ActorContextFilter.php | Identity/shared | Browser-session authorization; nothing API-shaped rides it (Wave C §2 wording) |
| License data an external verifier would need (snapshots/entitlements, revoked-state gating) | modules/License/Database/Migrations/2026-12-18-090000_CreateLicenseSnapshotsEntitlements.php; modules/License/Application/Commands/IssueEntitlementsForOrder.php:49-60 | License | Data exists; there is NO `POST /api/v1/licenses/verify` endpoint or any authorized non-session surface for it |
| `healthz` (the only non-HTML route) | app/Config/Routes.php:28 | app | Internal liveness literal; not a versioned API |

**SSOT controls (§8.1 + §12 row 22):**

| Control | Status | Evidence |
|---|---|---|
| API-001 Scoped PAT: SHA-256 hash at rest, expiration, granular scopes (`catalog:read`, `orders:read`, `licenses:verify`, `services:read`, `webhooks:manage`); OAuth2 | **ABSENT** | 0 api-key/PAT hits; 0 genuine OAuth2; the scope strings appear nowhere in code |
| API-002 `POST /api/v1/licenses/verify` authorized external license check (non-revoked) | **ABSENT** | No /api routes; no license-verify controller anywhere (searched License + License Presentation dirs) |
| API-003 Sliding-window per token/IP with `X-RateLimit-Remaining` + `Retry-After` and `Idempotency-Key` on mutations | **ABSENT** (token bucket only) | RateLimitFilter.php (no remaining-header, no token identity); no Idempotency-Key header handling |
| Row 22 gate: "Hash SHA-256 token, penegakan scope, sliding-window rate limit, & idempotency key" | **ABSENT** | as above |

## 4. Proposed bounded responsibilities and non-responsibilities

Responsibilities (candidate): PAT lifecycle (issue/hash/expire/revoke), scope catalog + enforcement, versioned `/api/v1` route surface with error envelope, per-token rate limiting + idempotency-key handling, external license verification endpoint (reads License via contract), API audit log, OpenAPI documentation.

Non-responsibilities: session auth and account tokens (Identity), entitlement truth and revocation policy (License), payment webhooks (Payment), internal rate limits on storefront routes (existing `ratelimit` wiring stays), OAuth2 provider for third-party login (out of scope unless owner adds it).

## 5. Dependencies and allowed direction

- Depends on: Identity (actor/user resolution), License (entitlement status query contract), Catalog/Order (read-model queries per scopes), shared kernel (Authorizer, ErrorResponse envelope, RateLimitFilter as base or a new token-keyed limiter reusing its cache posture ADR-0018).
- Direction: PublicAPI → read contracts of License/Catalog/Order only; nothing writes commerce aggregates; Identity owns the token table if the owner places it there (PROPOSED PublicAPI-owned table otherwise — a decision to record).

## 6. Candidate aggregates / entities / state machines

- ApiToken aggregate: id, token_hash (SHA-256), user_id, scopes[], expires_at, revoked_at, last_used_at; states PROPOSED `active → revoked | expired`.
- RateBudget: per-token sliding window counters (cache-backed).
- IdempotencyRecord: key → response fingerprint for mutation endpoints.

## 7. Candidate commands / queries / events / contracts

Commands: IssueApiToken, RevokeApiToken. Queries: VerifyLicense (maps to API-002), scoped read queries (`catalog:read`, `orders:read`). Contracts: must reuse `AuditWriterInterface`, `ErrorResponse::json` envelope, `SupportedCurrencies`/`Money` for any money in payloads (app/Common/Money/), License entitlement status query (to be exposed via a NEW narrow contract — the existing License module contracts are application-internal; reuse-by-contract, never table reads). Reuse `OpaqueId` (app/Common/Identity/OpaqueId.php) for public refs per ADR-0008.

## 8. Persistence ownership, migrations, constraints

- PROPOSED tables: `api_tokens` (UNIQUE token_hash, FK user_id, scopes JSON/VARCHAR set, expires_at, revoked_at), `api_idempotency_keys` (UNIQUE (token_id, idempotency_key), response_code, fingerprint, expires_at). Cache-based rate buckets (no table).
- Must NOT duplicate: `identity_tokens` (modules/Identity/Database/Migrations/2026-12-20-160000_CreateIdentityTokens.php — purpose column is `email_verify|password_reset` only), `license_entitlements`/`license_snapshots` (License-owned; API reads via contract), Shield's own user/token tables.

## 9. Authorization, scope, abuse controls, audit, retention

- Permissions: no API permissions exist (app/Common/Authorization/Permissions.php — none; the SSOT scope catalog `catalog:read` etc. is a DIFFERENT namespace from RBAC permission keys and must be designed as token scopes — NEW, PROPOSED, requires owner ratification of the scope list).
- Abuse: token-scoped rate limiting (NEW limiter; may reuse the Throttler + cache posture of RateLimitFilter.php:87-102), `Retry-After` on block (existing pattern), scope-escalation denial tests (Inventory §2 row 22 requirement).
- Audit: token issue/revoke and license-verify calls through `AuditWriterInterface` — existing writer; retention window for API audit NEW policy.
- Secret handling: raw token shown once at creation (the `identity_tokens` docblock storage policy, lines 22-27, is the recorded precedent: raw value never at rest).

## 10. User-facing / admin workflows and failure states

Developer: create token (scope picker, expiry), see it once, revoke. Admin: list/revoke any token, usage audit. Failure states: expired/revoked token → 401 envelope; insufficient scope → 403 with scope name; rate-limit → 429 + `Retry-After` + `X-RateLimit-Remaining`; duplicate `Idempotency-Key` → replay stored response; license verify of unknown/revoked license → explicit non-active result (never 500).

## 11. Business decisions needed

| Decision | Existing DEC id | Status |
|---|---|---|
| Public API product policy (partner onboarding, SLA, developer terms, disclosure) | named "API/integration policy" in docs/audit/MODULE-28-MASTER-INVENTORY.md §5 — unnumbered | fold into **DEC-039 PROPOSED** ("Public API product policy & scope catalog") |
| Scope catalog ratification (the five SSOT scope strings) | none — same DEC-039 | new |
| Quotas/rate policy per token tier | none — **DEC-040 PROPOSED** | new |
| OAuth2 requirement (PAT-only vs full OAuth2) | none — **DEC-041 PROPOSED** | new |
| Gateway/provider adjacency already decided | **DEC-006** PayPal (PRD line 1584), **DEC-007** international gateways Post-MVP (PRD line 1585) | recorded |

## 12. MVP / post-MVP recommendation

**Recorded CONFLICT first:** docs/PRD-v2.2.md §4.2 line 249 records "API publik/partner dan integrasi pihak ketiga" as Post-MVP — the clearest written scope record among the five domains — while the SSOT §12 row 22 (line 747) and §11 smoke check #7 (line 718, `POST /api/v1/licenses/verify` with rate-limit active) declare it release-gate mandatory. Register row D22 records the conflict verbatim. Recommendation (PROPOSED): treat as POST_MVP per the existing PRD record unless the owner explicitly reconciles the SSOT gate; the only MVP-coupled fragment is the license-verification endpoint, which is worthless without the API-001 token foundation — so no partial MVP slice is recommended. Until the owner reconciles, status stays OWNER_DECISION_REQUIRED. `owner approval status: NOT GRANTED`.

## 13. Test strategy

- Unit: scope matcher (grant/deny matrix), token hash/verify, expiry logic.
- DB integration: token persistence + revocation; idempotency-key replay table semantics.
- Cross-module: verify endpoint vs License revocation state (`revoked` → non-active), refund linkage.
- Security: scope-escalation (token with `catalog:read` hitting orders endpoint), token brute-force throttle, hash-at-rest assertion (no raw token column), error-envelope leakage lanes.
- Concurrency: parallel verify under rate limit; idempotency-key race (two simultaneous same-key mutations → one effect).
- Browser smoke: developer token CRUD page; admin revocation list.

## 14. DO NOT IMPLEMENT

- Do NOT expose internal session-authenticated controllers as "API" by removing the session filter — API-001 requires its own token enforcement.
- Do NOT invent quota numbers, scope lists beyond the SSOT's five, or partner terms (DEC-039..041 PROPOSED, unapproved).
- Do NOT reuse `identity_tokens` for API tokens (different purpose contract, Identity-owned table).
- Do NOT read `license_entitlements` tables directly from an API controller — contract-only access (work order §5.1).
- Do NOT implement OAuth2 by default — it is an owner decision (DEC-041); the SSOT says "OAuth2 only if required" (Inventory §2 row 22).
- Do NOT place API routes inside existing module route files — a versioned `/api/v1` surface needs its own boundary (PROPOSED) with owner-ratified scope.

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — PRD §4.2 line 249 records the public/partner API as Post-MVP while the SSOT §11/§12 release gate mandates it with named controls; the conflict is recorded unresolved and the scope catalog/quota/OAuth2 policies (DEC-039..041 PROPOSED) are unapproved.
