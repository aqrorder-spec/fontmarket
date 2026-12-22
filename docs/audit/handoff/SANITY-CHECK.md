# Sanity Check — Every Agent Session / Every PR

## S0 — Repository integrity

```bash
git status --short --branch
git diff --check
git log -5 --oneline --decorate
composer validate --strict
```

Expected: clean baseline before edits; no whitespace errors; composer metadata valid. After edits, only intended files appear.

## S1 — Boot / route / config

```bash
composer install --no-interaction --prefer-dist
php spark list
```

Verify:
- `CI_ENVIRONMENT` is correct.
- Production guard is effective for both HTTP and Spark.
- Auto-routing disabled.
- Every active module route file is included exactly once.
- Every mutating browser route is CSRF protected.
- Only webhook route patterns are CSRF-exempt.
- Health endpoint is not an information leak.

## S2 — Database / migration

Run only on a disposable clean MySQL 8.4 database:

```bash
php spark migrations:gate inventory
php spark migrations:gate pre
php spark migrate --all
php spark migrations:gate post
php spark migrate:status
```

Expected: inventory valid; clean DB pre-check passes; migration completes; schema manifest/FK/unique floors/history==inventory pass; no pending migrations. Compare actual output to the current runbook, not hard-coded old counts.

## S3 — Tests / build

```bash
vendor/bin/phpunit
npm ci
npm run build
```

Expected: zero errors/failures/risky tests; build succeeds. Record exact counts and runtime. Use CI's actual PHP/MySQL matrix as authority.

## S4 — Security / architecture

```bash
composer audit
composer cs
```

Also run the repository's architecture/security feature tests. If `composer audit` or a tool is unavailable, record `NOT RUN` with reason; do not silently omit.

Manual/automated checks:
- authz/IDOR matrix
- CSRF and webhook signature/replay
- upload quarantine and fail-closed scanner
- production posture guard (web + CLI)
- secret and PII redaction
- secure headers/cookies/CORS/rate limits
- pagination/filter bounds and SQL injection
- XSS output encoding
- audit trail on privileged actions

## S5 — Diff / docs / handoff

```bash
git diff --check
git diff --stat
git status --short
```

Check PRD/ADR/TRACEABILITY/CHECKPOINTS/PROGRESS/runbooks are aligned. Report untested work explicitly. No `DONE` without evidence tier and acceptance criteria.
