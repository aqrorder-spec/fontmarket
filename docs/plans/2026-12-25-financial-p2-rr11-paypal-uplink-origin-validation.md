# Financial Follow-up — P2-FIN-RR-11: Strict PayPal `up`-link Origin Validation

**Priority:** P2 / financial-integrity hardening  
**Status:** READY TO FILE — GitHub issue creation was blocked by repository integration permissions; follow-up required before declaring the financial audit fully closed  
**Repository:** `aqrorder-spec/fontmarket`  
**Observed source baseline:** `a2168a2c963097e189db743a294b1df691542f6c` (Batch O, RR-09 implementation)  
**Documentation tip checked:** `831859d80258b2a32b707a89953e4a6f2820ddc4`  
**Affected code:** `modules/Payment/Infrastructure/Adapters/PayPal/PayPalPaymentGateway.php`  
**Related decisions:** ADR-0036, D3 (RR-09)  
**Related issue:** issue draft `[P2-FIN-RR-11]` (not yet created on GitHub)

---

## 1. Executive directive

Close the remaining URL-origin validation gap in PayPal refund-resource capture identity parsing. The `links[].href` value for the `up` relation is untrusted provider response data. It may be used only as evidence when it is an absolute HTTPS URL whose origin matches the configured PayPal API origin and whose path is exactly the documented capture resource path:

```text
/v2/payments/captures/{capture_id}
```

A URL that is relative, root-relative, protocol-relative, non-HTTPS, foreign-origin, has user-info, a disallowed port, query/fragment, malformed path, or invalid capture identifier MUST NOT produce a capture ID. Return `null`; the existing PayPal recovery policy must then create a durable `capture_identity_missing` manual-review case before finalization.

**Do not fetch the `href`. Do not follow redirects. Do not use the final path segment as a fallback. Do not infer capture identity from amount, order, refund ID, request path, or any other field.**

This is a narrow adapter-boundary fix. Do not alter the generic finalizer's identity policy, recovery-case lifecycle, database schema, refund state machine, retry lease contract, or webhook correlation ladder.

## 2. Verified root cause and reproductions

Current helper `PayPalPaymentGateway::captureIdFromUpLinkHref()` checks the host only when the parsed host is non-empty, then validates only the path. This means a root-relative URL has no host and can bypass the host test while its path still matches. The helper also does not require HTTPS, so an HTTP URL on a PayPal-looking host can pass.

The following shapes can currently produce a capture ID and MUST be rejected:

```text
/v2/payments/captures/CAP-REL
http://api-m.paypal.com/v2/payments/captures/CAP-HTTP
```

The current regex also uses a broad `*.paypal.com` suffix check. The safer contract is to match the **configured API origin**, not to accept any subdomain under the parent domain. `PayPalEnvironment` already carries the trusted deployment-selected `apiBaseUrl` (sandbox or live); use that configured origin as the expected origin for the adapter response link.

Current parser/test locations:

- `PayPalPaymentGateway::captureIdFromLinks()`
- `PayPalPaymentGateway::captureIdFromUpLinkHref()`
- `PayPalGatewayTest::testAWellFormedUpLinkParsesTheExactCaptureId()`
- `PayPalGatewayTest::testAMalformedUpLinkPathProducesANullCaptureIdNeverATrailingToken()`
- `PayPalGatewayTest::testAForeignUpLinkHostIsRejected()`

The existing tests cover missing links, blank links, malformed paths, foreign hosts, sandbox/live PayPal hosts. They do not cover root-relative URLs or HTTP scheme downgrade.

## 3. Required security contract

### 3.1 Trust the configured origin, not the response URL

Use the injected `PayPalEnvironment::$apiBaseUrl` as the expected origin. Parse and validate both the configured base URL and the returned `href`.

The returned link is acceptable only when all conditions hold:

1. It is a syntactically valid absolute URL.
2. Scheme is exactly `https` (case-insensitive comparison after parsing).
3. Host is present and equals the configured API base host after lowercase normalization. Do not use `str_contains`, a suffix check, or a permissive `*.paypal.com` match.
4. Port is the default HTTPS port (`443`) or omitted. Do not accept arbitrary ports. If the configured base URL explicitly carries a port, document and compare the expected origin consistently; production PayPal origins should remain HTTPS/443.
5. User-info (`user:pass@host`) is absent.
6. Query string and fragment are absent. This relationship needs no query or fragment to identify the capture.
7. Path matches exactly `/v2/payments/captures/{capture_id}` with exactly one non-empty identifier segment and no extra/trailing segment.
8. The capture identifier matches the existing safe opaque-ID character policy (`[A-Za-z0-9_-]+`) and is not decoded from an ambiguous/encoded path segment. Percent-encoded separators, dot segments, backslashes, control characters, whitespace, and encoded path tricks must fail closed.

The configured environment base currently supports the documented sandbox host `api-m.sandbox.paypal.com` and live host `api-m.paypal.com`. Use the configured host so sandbox links cannot silently cross to live (or vice versa). If another PayPal API origin is intentionally supported later, it must be added through an explicit configuration/allowlist decision and tests, not through a broad hostname suffix.

### 3.2 Defensive parsing requirements

- Handle `parse_url()` failure and missing components without warnings or type errors.
- Reject leading/trailing whitespace instead of silently repairing an untrusted `href`.
- Reject control characters and backslashes before parsing.
- Reject protocol-relative (`//host/path`), root-relative (`/path`), and path-relative (`v2/...`) references.
- Reject non-HTTPS schemes (`http`, `ftp`, `javascript`, etc.).
- Reject opaque or malformed URLs, credentials/user-info, unexpected ports, query, and fragment.
- Compare normalized scheme/host and normalized default port as origin components; do not compare raw URL substrings.
- Validate the path only after origin validation.
- Return `null` to the caller on any invalid or absent link. Do not throw for an ordinary untrusted link shape; preserve existing provider resource parsing behavior.
- Never issue an HTTP request to the `href`; the API GET remains only the existing fixed-path `GET /v2/payments/refunds/{refundId}` call built from the local movement ID.

### 3.3 Preserve recovery behavior

No changes to the existing RR-09 policy:

- PayPal recovery requires an authoritative capture ID.
- Missing/invalid `up` link yields `captureId = null`.
- `RetryRefundOperation::recoverKnownMovement()` must continue routing that resource to durable manual review with `capture_identity_missing` before finalization.
- A valid exact capture proceeds through the canonical finalizer, where it is checked against the locked payment transaction's `provider_txn_id`.
- A foreign but syntactically valid PayPal capture ID continues to fail the finalizer's exact capture comparison and routes to the existing contradictory-resource manual-review path.
- Non-PayPal providers retain their own policy; do not apply PayPal's requirement globally.
- Lease release remains token-guarded CAS; no stale worker may clear another worker's lease.

## 4. Suggested implementation shape

Refactor only the helper boundary, keeping the API readable and testable. A small private helper such as `isTrustedPayPalApiHref(string $href): bool` or a focused value object is acceptable, provided the configured-origin comparison remains inside the PayPal adapter boundary.

Recommended sequence:

1. Read `PayPalEnvironment::$apiBaseUrl` and parse the configured base URL once for the comparison.
2. Validate the configured origin itself is HTTPS, has a non-empty host, has no user-info/query/fragment, and uses the expected port. If adapter configuration is invalid, fail the adapter closed with an appropriate configuration/gateway exception rather than accepting arbitrary response links.
3. Validate the untrusted `href` is non-empty, has no surrounding whitespace/control characters/backslashes, and is an absolute URL.
4. Parse it; require HTTPS, exact configured host match, no user-info, no query/fragment, and HTTPS port semantics.
5. Match the path against the exact capture resource shape and extract only the capture ID segment.
6. Return `null` if any check fails; never attempt fallback parsing.

Do not add a generic HTTP URL fetch utility, redirect handler, network probe, DNS resolution, or SSRF “validation by fetching.” The URL is data to parse, not a URL to visit.

## 5. Required regression tests

Extend `tests/unit/Modules/Payment/PayPalGatewayTest.php`. Tests should exercise the real adapter parser via the existing fake HTTP transport, not duplicate the implementation logic in the test.

### 5.1 Valid cases

- Exact sandbox configured origin + `/v2/payments/captures/{id}` → exact capture ID.
- Exact live configured origin + `/v2/payments/captures/{id}` → exact capture ID.
- Host case normalization, if supported by the URI parser, still resolves to the same exact host.
- Explicit default port `:443` may be accepted only if origin normalization explicitly treats it as the same HTTPS origin.
- Multiple links: ignore invalid `up` links and accept a later valid `up` link only if the contract intentionally permits that behavior; otherwise reject ambiguous multiple `up` links. Choose one deterministic policy and test it. Prefer failing closed on conflicting multiple valid `up` IDs.

### 5.2 Must return `captureId = null`

At minimum add cases for:

| Input shape | Expected |
|---|---|
| `/v2/payments/captures/CAP-REL` | null |
| `v2/payments/captures/CAP-REL` | null |
| `//api-m.paypal.com/v2/payments/captures/CAP-PROTO` | null |
| `http://api-m.paypal.com/v2/payments/captures/CAP-HTTP` | null |
| `ftp://api-m.paypal.com/v2/payments/captures/CAP-FTP` | null |
| foreign host | null |
| `https://api-m.paypal.com.evil.example/...` | null |
| `https://evil@api-m.paypal.com/...` | null |
| `https://api-m.paypal.com@evil.example/...` | null |
| same host but non-default port | null |
| URL with query string | null |
| URL with fragment | null |
| path `/v2/payments/refunds/{id}/up` | null |
| path with nested capture segment | null |
| trailing slash | null |
| empty capture segment | null |
| percent-encoded slash/separator or encoded path traversal | null |
| backslash or control-character input | null |
| URL with surrounding whitespace | null |
| relative URL with query/fragment | null |

### 5.3 Recovery integration behavior

Extend or preserve `tests/integration/Modules/Payment/RefundRetryRecoveryIntegrationTest.php` and its unit equivalent:

- Root-relative and HTTP downgrade links both produce `captureId = null` from the real adapter parser.
- That null reaches the PayPal capture policy and creates the durable `capture_identity_missing` case.
- Refund remains non-terminal/open; no order mutation, no terminal audit, no `finance.refund_processed` outbox event, and therefore no Finance ledger booking.
- The attempt's own lease is released with the existing CAS. A different/newer lease token must remain untouched.
- A valid exact-origin capture still recovers successfully through the canonical finalizer.
- A foreign capture ID at a trusted origin remains a capture mismatch and is not accepted.

## 6. Non-regression requirements

The patch must not:

- Modify `RefundCaptureIdentityPolicy` semantics unless a test exposes a genuine defect.
- Weaken P1-FIN-RR-04 exact movement ID / `custom_id` correlation.
- Weaken P1-FIN-RR-05 strict lease fencing including stored `NULL` semantics.
- Change RR-06 recovery-case verdict agreement or CAS behavior.
- Change RR-07 initial/retry shared lease ownership.
- Change RR-08 currency validation or `Common\Money\SupportedCurrencies`.
- Change the webhook capture correlation behavior; this follow-up is specifically for PayPal refund-resource recovery parsing.
- Add migrations or alter repository contracts; no schema change is expected.
- Log or persist credentials, authorization headers, full raw provider payloads, or sensitive URLs unnecessarily.

## 7. Required verification gates

Run locally before push:

1. `PayPalGatewayTest` focused suite.
2. `RetryRefundOperationTest` focused suite.
3. `RefundRetryRecoveryIntegrationTest` focused suite.
4. Full Payment unit and integration suites.
5. Full project test suite.
6. Security harness.
7. Static analysis / architecture / contract fixtures required by the repository CI.
8. Composer audit and Vite build.

Then run GitHub Actions on the implementation commit:

- Main CI all steps green.
- MySQL 8.4 concurrency lane executes with zero skips and preserves R1–R13 plus M-R1–M-R4.
- Schema Contract Matrix: no rerun is required if the patch remains adapter/test-only and does not touch migration/repository contract paths; record the reason. If any schema/repository contract path changes, run the matrix on MySQL 8.4 and MariaDB 11.4 plus parity.
- Re-fetch `origin/main` and prove the final docs-only closeout commit contains no untested source changes.

## 8. Acceptance criteria

Close this issue only when all are true:

- [ ] Root-relative, path-relative, protocol-relative, HTTP, non-HTTPS, foreign-origin, user-info, bad-port, query/fragment, malformed-path, encoded-segment, whitespace, backslash, and control-character inputs cannot produce a capture ID.
- [ ] A valid HTTPS link on the exact configured PayPal API origin and exact capture path returns the exact capture ID.
- [ ] Sandbox and live configured origins are tested independently; no environment crossover is accepted.
- [ ] No `href` is fetched and no redirect is followed.
- [ ] Invalid or missing capture identity still creates durable `capture_identity_missing` manual review before finalization, with zero financial side effects.
- [ ] Correct capture proceeds; foreign capture remains refused.
- [ ] Lease, movement, `custom_id`, amount, currency, recovery-case, outbox, audit, and ledger invariants remain green.
- [ ] Main CI green; MySQL 8.4 concurrency zero skips; all regression counts and run links recorded.
- [ ] ADR-0036 amendment, this plan, `docs/PROGRESS.md`, and issue closeout comment record actual implementation commit and CI evidence.

## 9. Suggested branch / commit plan

- Branch: `fix/payment-p2-fin-rr-11-paypal-uplink-origin`
- One focused code/test commit for the adapter parser and tests.
- Follow with a docs-only closeout commit after CI is green.
- Do not close this issue based on unit tests alone; the recovery integration and full CI are required.

## 10. Final report format

The implementation agent must report:

1. Root cause and exact parser change.
2. Accepted/rejected URL matrix, including absolute-origin rules.
3. Unit/integration test counts and assertions.
4. Proof no URL fetch/redirect was introduced.
5. Recovery side-effect assertions for invalid links.
6. MySQL 8.4 concurrency result and zero-skip proof.
7. Main CI URL, commit SHA, schema-matrix rationale/result.
8. Updated ADR / plan / progress references.
9. Explicit statement that P1 RR controls and RR-07/RR-08 remain unchanged.

**Release gate:** `P2-FIN-RR-11` must be CLOSED with source-bound CI evidence before declaring the financial consistency audit fully closed and handing the project to Asset–S3 Distributed Consistency.

---

## 11. Implementation record (2026-12-25, Asia/Jakarta)

**Branch:** `fix/payment-p2-fin-rr-11-paypal-uplink-origin` → **PR #8** (base `main`).
**Implementation commit:** `8746b27` (one focused code/test commit per §9) — "fix(payment): P2-FIN-RR-11 — strict configured-origin validation for the PayPal up link".
**Docs closeout commit:** the docs-only commit on PR #8 immediately after `8746b27` ("docs(audit): record P2-FIN-RR-11 CLOSED — ADR-0036 D4 amendment + this plan's implementation record + PROGRESS row"; docs paths only — no source changes).

### 11.1 Root cause and exact parser change
`captureIdFromUpLinkHref()` checked the host only when `parse_url($href, PHP_URL_HOST)` was non-empty — a root-relative URL had no host and bypassed the host test while its path still matched; the scheme was never required, and the host test was a broad `*.paypal.com` suffix. The rewrite (all inside the PayPal adapter boundary):

- New `trustedApiOrigin()` parses and caches the CONFIGURED `payment.paypal.apiBaseUrl` once: it must be a bare HTTPS origin (scheme exactly https, non-empty lowercase host, no user-info/query/fragment, no path, valid port; omitted port == 443). An invalid CONFIGURED origin fails the adapter CLOSED with a typed `GatewayUnavailable` (configuration names in the message only — no secrets, no raw URLs echoed).
- The untrusted `href` is data to parse: reject whitespace/control characters/backslashes ANYWHERE (never trimmed or repaired); `parse_url`; require scheme exactly `https` (root-relative, path-relative, protocol-relative and every non-HTTPS scheme fail); reject user-info (`user`/`pass` both directions); require the host to EQUAL the configured host after lowercase normalization (no suffix, no wildcard, no substring); require default-port semantics (omitted == 443; an explicitly configured port compares consistently); reject query and fragment; require the path to be exactly `/v2/payments/captures/{id}` with one opaque `[A-Za-z0-9_-]+` segment — the identifier is NEVER urldecoded (encoded separators/traversal fail the character policy). Any failure returns `null` — never an exception for a link shape, never a fallback parse.
- `captureIdFromLinks()` now applies a deterministic multi-link policy: INVALID `up` links are ignored; a later valid link is accepted; IDENTICAL valid links converge on the same id; CONFLICTING valid ids are ambiguous and fail closed (null).
- No HTTP request, redirect, or DNS resolution is ever performed against the `href`; the only provider call remains the fixed-path `GET /v2/payments/refunds/{refundId}` built from the local movement id (proven by the transport journal assertions).

### 11.2 Accepted/rejected URL matrix (unit evidence — `PayPalGatewayTest`, 57 tests / 259 assertions)
Accepted: exact sandbox configured origin + path; exact LIVE configured origin + path (each iteration constructs its own gateway against that configured origin — tested independently, no crossover); host-case normalization (`API-M.SANDBOX.PAYPAL.COM`); explicit `:443`; identical duplicate valid links; an invalid link followed by a valid one.
Rejected (null): root-relative, path-relative, protocol-relative (+ relative-with-query/fragment), `http://`, `ftp://`, foreign hosts, a live-origin link against a sandbox-configured adapter (crossover), suffix-domain (`api-m.sandbox.paypal.com.evil.example`), user-info in both directions (`evil@host` / `host@evil`), non-default port `:8443`, query string, fragment, refunds-path trap (`/v2/payments/refunds/{id}/up`), nested capture segments, trailing slash, empty capture segment, `CAP-1/..`, percent-encoded separator/traversal (`%2F`, `%2e%2e`), leading/trailing whitespace, embedded `\x01` control character, embedded backslash, conflicting valid up links, and (fail-closed config) a non-HTTPS / path-bearing / user-info-bearing configured origin.

### 11.3 Recovery integration evidence (`RefundRetryRecoveryIntegrationTest`, 21 tests / 129 assertions)
The REAL PayPal adapter (over the scripted fake transport) feeds `RetryRefundOperation`: root-relative and HTTP-downgrade up links produce `captureId = null` → durable `capture_identity_missing` case on the real schema; refund stays non-terminal (`approved`); zero `finance.refund_processed` outbox events (no Finance ledger booking); zero terminal audit; zero order mutation; the attempt's own `retry_lease_token` is NULL after the CAS release. The exact-origin capture still recovers through the canonical finalizer (1 outbox event, no case row); a foreign capture id at the trusted origin remains a capture mismatch (`resource_contradictory`), never accepted. The unit equivalent (`RetryRefundOperationTest`, 37 tests / 192 assertions) drives the same real parser in-memory with the same outcomes.

### 11.4 Transport-lane adaptation
`PayPalHttpTransportLaneTest` keeps the REAL sandbox HTTPS origin as the configured trust anchor; the new test-only `Tests\Support\Payment\LoopbackPayPalHttpTransport` decorator routes the socket call to the loopback mock server, so the real `CurlPayPalHttpTransport` is still exercised over a real socket (16 tests / 106 assertions, green) and the fake server's up links now carry the configured origin.

### 11.5 Local verification gates (sandbox PHP 8.4.28)
1. `PayPalGatewayTest` — OK (57 tests / 259 assertions). 2. `RetryRefundOperationTest` — OK (37 / 192). 3. `RefundRetryRecoveryIntegrationTest` — OK (21 / 129). 4. Full Payment unit 281 / 1249 + integration 47 / 317 — OK. 5. Full `Tests` suite — 1680 tests / 7822 assertions, 30 skipped (env-gated MySQL-only lanes) — OK. 6. `Security` harness — 258 tests / 828 assertions — OK. 7. `composer audit --locked` — no advisories. 8. `npm run build` (Vite) — OK.

### 11.6 CI evidence (PR #8, commit `8746b27`)
- **Main CI run `51646413062` — SUCCESS** (pull_request event): migration gate chain green; Tests 1680 / 7823 with 30 MySQL-only skips; Security harness 258 / 828; **MySQL 8.4 concurrency lane `OK (30 tests, 1765 assertions)` — ZERO skips** (R1–R13 + M-R1–M-R4 preserved); composer audit exit 0 (record-only); Vite build OK. Run URL: https://github.com/aqrorder-spec/fontmarket/actions/runs/51646413062
- **Schema Contract Matrix: NOT rerun — rationale recorded.** The patch is adapter/test-only: no migration, no repository contract, no schema-consumed path changed (`git diff --name-only` on `8746b27` = 1 module adapter file + 6 test/support files). Per §7 no matrix rerun is required.
- The docs-only closeout commit contains no untested source changes (docs paths only — verified by diff before push).

### 11.7 Non-regression statement
`RefundCaptureIdentityPolicy` semantics, P1-FIN-RR-04 exact movement-id/`custom_id` correlation, P1-FIN-RR-05 strict lease fencing including stored NULL, RR-06 recovery-case verdict agreement/CAS, RR-07 initial/retry shared lease ownership, RR-08 canonical currency validation, and the webhook capture-correlation ladder are UNCHANGED. No migrations, no repository contracts, no schema changes, no new dependencies.
