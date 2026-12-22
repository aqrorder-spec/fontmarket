# Security Harness — Required Test and Runtime Assurance

**Status:** proposed harness specification. Do not describe these checks as implemented until executable tests/workflow steps exist and CI proves them.

## Current security controls observed

- `app/Config/Filters.php`: global CSRF except `webhooks/*`; global `ActorContextFilter`; global `SecureHeaders` after-filter; Shield session alias; explicit route groups.
- `app/Config/Security.php`: session CSRF, token regeneration enabled, production redirect on CSRF failure.
- `app/Config/Routes.php`: `setAutoRoute(false)`; explicit module include list.
- `docs/ARCHITECTURE.md`: use-case permission boundary, ownership checks, private asset lifecycle, webhook signature/idempotency, secret redaction policy.
- `docs/permission-matrix.md`: deny-by-default roles/permissions.
- `docs/runbooks/WAV-01-HANDOFF.md`: S3 and real AV scanner remain deferred; production posture requires explicit `FONTMARKET_ACK_UNSAFE_POSTURE=1` acknowledgment until real adapters are deployed. This flag is an acknowledged risk, not a security fix.

## Harness layers

### A. Static / dependency / configuration

- `composer validate --strict`
- `composer audit` (if supported by the installed Composer version; record advisory output and exit status).
- PHP-CS-Fixer dry run: `composer cs`.
- Scan repository for likely secrets (e.g. gitleaks if adopted); fail on verified credentials, not benign placeholders.
- Assert `.env`, private keys, credentials and generated runtime files are not tracked.
- Assert `setAutoRoute(false)` and explicit route aggregation remain enabled.
- Assert production posture guard runs for both web and Spark CLI boot paths.
- Assert no raw SQL calls in Application Queries; retain architecture test.
- Assert no direct cross-module model/table coupling.

### B. Authentication / session / authorization

For every protected route and use case:
- Anonymous request denied or redirected as intended.
- Authenticated user lacking permission receives 403.
- User with permission but wrong resource owner receives 404/403 without data leakage.
- Correct owner + permission succeeds.
- Privilege changes and sensitive mutations produce audit records.
- Session fixation protection and cookie flags are verified in deployed config.
- MFA policy for privileged users is tested as a complete enrollment/challenge flow before treating it as production MFA.

### C. CSRF / webhook boundary

- Browser state-changing routes reject missing/invalid CSRF token.
- Webhook routes are the only CSRF exception and must reject missing/invalid signature.
- Verify provider identity, timestamp/replay window where supported, event ID uniqueness, amount, currency, order reference, and idempotent replay behavior.
- Webhook handler must not trust browser session or client-supplied payment status.
- Rate-limit webhook endpoint without breaking provider retry behavior.
- Keep fake gateway clearly sandbox-only. No production claim until provider sandbox certification is captured.

### D. Upload / object storage / malware scan

- Validate extension allowlist, MIME from bytes, magic bytes, size limits, checksum, path/object key generation.
- Reject traversal, absolute paths, null bytes, double extensions, spoofed MIME, oversized payloads, archive bombs and malformed fonts.
- Quarantine first; asset cannot become `ready` before successful scanner result.
- Scanner error/timeout/unknown result must fail closed.
- Download endpoint requires valid entitlement and grant; private object must never be publicly addressable.
- Signed URL must be short-lived, scoped to exact object, redacted from logs.
- Production S3 + real AV adapter are owner-deployed blockers; local adapter/fake scanner tests do not prove them.

### E. Data / privacy / output

- Stored XSS tests for product title, description, specimen text, creator profile, coupon labels and admin settings.
- SQL injection tests on search, filters, sort, pagination and IDs; use allowlists for sort columns and parameter binding.
- IDOR matrix for product, assets, orders, entitlements, receipts, payouts and settings.
- PII/secrets redaction tests for logs, exceptions, audit metadata, webhook payloads and failed jobs.
- Ensure analytics event payloads are allowlisted and do not capture passwords, tokens, payment data or unnecessary PII.
- Verify retention and deletion jobs preserve legal/financial audit requirements.

### F. HTTP hardening / abuse

- Verify HSTS only when HTTPS is correctly terminated; CSP, frame-ancestors/X-Frame-Options, nosniff, Referrer-Policy and Permissions-Policy are appropriate to actual app needs.
- Verify secure, HttpOnly, SameSite session cookies in production.
- Rate limits: login, register, password reset, email resend, checkout creation, download grants, specimen beacon and webhook (provider retry-aware).
- Bound request body, pagination, filter cardinality, search length and batch IDs.
- Check CORS is restrictive; no wildcard credentials.
- Verify error pages do not expose stack traces, SQL, paths, secrets or debug toolbar in production.

## Minimum CI gate acceptance

A security harness is accepted only when:
1. It runs on every pull request and push to main.
2. Every test has a stable assertion and fails on regression.
3. It has no network dependency on live payment/storage/email providers.
4. External integrations have separate owner-run staging evidence.
5. Reports are uploaded even on failure (`if: always()`), but failed checks still fail the job.
6. Security exceptions are documented with owner, expiry/review date, mitigation and evidence.
7. No blanket `continue-on-error`, skipped suite, or weakened assertion masks failure.

## Release-blocking findings

- Unauthorized access / IDOR / privilege escalation.
- Webhook signature bypass or duplicate financial effect.
- Entitlement issued before verified payment.
- Asset downloadable before clean scan / entitlement.
- Secret or sensitive PII leakage.
- Production boot with unsafe local/no-op storage/scanner without explicit risk acceptance.
- Missing migration or destructive migration without tested recovery.
- Debug mode / stack trace exposure in production.
