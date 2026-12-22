# ADR-0020 — Route-filter rate limiting (token bucket) on the PRD §14.1 abuse surfaces

- **Status**: ACCEPTED (2026-12-22; session-13 security-harness batch,
  executed under the owner order "Pelajari dokumen attach terbaru, buat
  rencana yang matang, dan eksekusi semua nya" — the attached
  SECURITY-HARNESS layer F names the rate-limit requirement explicitly)
- **Context**: PRD §14.1 line 1101 mandates "Rate limit login, password
  reset, registration, dan sensitive actions"; §14.3 threat-model rows
  name rate limits against account takeover and bot/abuse traffic; the
  E2E-ESC "Abuse" row expects 429/throttle with no service crash. Before
  this ADR the codebase had NO rate limiting anywhere (grep: no
  throttle/ratelimit hits in app/ or modules/).

## Decision

1. **Mechanism**: a shared-kernel route filter
   (`Common\Filter\RateLimitFilter`, alias `ratelimit`) wrapping the
   framework `CodeIgniter\Throttle\Throttler` (token bucket) over the
   shared cache service — array handler in tests, the ADR-0018 cache
   backend (file MVP / Redis at deploy) in production, so throttle state
   is process/Redis-consistent per deployment.
2. **Wiring** (per-route filter arguments, `ratelimit:capacity,window`):
   - auth register/login/forgot/reset POST + account verify-resend POST:
     `10/60`
   - checkout session confirm POST: `10/60`
   - account download-grant POST: `20/60` (per entitlement path — the
     bucket key includes the full URI path, so each `(:num)` entitlement
     holds its own bucket)
   - catalog specimen beacon POST: `30/60`
3. **Bucket key**: `ip + lowercased request path` (charset-restricted —
   the cache config reserves `:` and the FileHandler throws on reserved
   key characters). Per-IP + per-path scoping means hammering one
   endpoint cannot exhaust another endpoint's budget, and one IP cannot
   silence another client.
4. **Block response**: `429` + `Retry-After` (seconds to next token) +
   plain-text body; the controller is never reached (pre-controller
   before-filter), so no state change is possible while throttled.

## Rationale / limits

- The NUMBERS are **security-engineering defaults, not business policy**:
   they encode no pricing/terms decision (TBD protection per
   AGENT-RULES #3) and are per-deployment tunable by editing the route
   filter arguments. This distinction is recorded so a future PO review
   can retune without an ADR rewrite; only a MECHANISM change needs a new
   ADR.
- Deliberately NOT global CSRF-exempt-aware: webhooks stay protected by
   provider signature (their own trust boundary) and are NOT throttled
   per-provider-retry (SECURITY-HARNESS layer C: "Rate-limit webhook
   endpoint without breaking provider retry behavior") — provider retry
   tolerance is unknown until DEC-006 picks a gateway, so webhook
   throttling is deferred with that decision.
- Test-lane isolation is a base-TestCase concern (throttler service +
   `throttler_*` MockCache keys reset per test) — production semantics
   untouched; see MEMORY session-13 for the stale-shared-throttler trap
   that motivated it.

## Consequences

- Feature lane `RateLimitFilterTest` proves the P0 behavior: first 10
  login attempts reach the controller, the 11th returns 429 with
  Retry-After and no controller side effects, and the bucket reset
  restores service (rolling gate, not a ban); the beacon bucket blocks
  at 31.
- CI gains the named Security testsuite (`phpunit --testsuite Security`)
  that fails the job on any harness regression.
