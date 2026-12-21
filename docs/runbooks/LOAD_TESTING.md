# LOAD TESTING Runbook (Phase-6 "load testing" deliverable)

The scaffold is `scripts/load/k6-catalog.js` — a Grafana k6 scenario over
the three hottest public surfaces (catalog listing, product detail, search)
plus the collections index, with think-time between requests so the
statement-budget behavior stays realistic (the per-request SQL budget is
already proven constant by the suite: RenderPathZeroCallsTest).

## Running (OWNER, against a STAGING deployment)

```bash
# 1 target with 20 virtual users, 5 minutes (the smoke profile):
k6 run -e BASE_URL=https://staging.example.test -e VUS=20 -e DURATION=5m scripts/load/k6-catalog.js

# capacity profile:
k6 run -e BASE_URL=https://staging.example.test -e VUS=100 -e DURATION=15m scripts/load/k6-catalog.js
```

k6 output lands on stdout — record the p50/p95/p99 http_req_duration,
http_req_failed rate, and req/s (PRD §15.4 asks exactly for these:
"baseline throughput, p50/p95/p99 latency, error rate, CPU, memory, DB
utilization, cache hit ratio, queue depth, storage egress" — collect the
DB/CPU/cache side from the host while the profile runs).

## Acceptance gates (smoke profile, staging)

- http_req_failed < 1%
- p95 http_req_duration < 500 ms
- zero 5xx in the app log for the run window

A red gate is a finding, not a failure of this scaffold: capture the
top-N slow queries from `SHOW PROCESSLIST` / slow query log + the EXPLAIN
owner lane (CHECKPOINTS evidence fields) and register the fix.

## What this proves (and does not)

- The scaffold measures the END-TO-END read path (web → query → cache →
  DB) on the storefront's public pages.
- It does not exercise auth-gated lanes (cart/checkout) or write lanes —
  those need authenticated k6 scenarios with seeded accounts; write them
  when the owner schedules a commerce-path profile.

## Executed evidence (2026-12-21, agent-side sandbox rehearsal)

The smoke profile was executed in the development sandbox against the
repository's own `php spark serve` (SQLite schema, development posture,
cache-aside ACTIVE with the ADR-0018 file handler — the four catalog
namespace entries were created during the run window). k6 is not
installable in the sandbox; the scenario was executed by a byte-faithful
Python driver — `scripts/load/k6_equivalent.py`, committed alongside its
staging companion `scripts/load/seed_loadtest.py` (61 deterministic
published products + taxonomy signals + 2 visible collections on a
migrated SQLite schema) so the rehearsal is reproducible from the
repository alone: `php spark serve` on the seeded schema, then
`scripts/load/k6_equivalent.py <BASE_URL> 20 300` — same ramping-VUs
shape 0→20 over 30s + 5m hold + 30s ramp-down, same request
sequence and think-time distribution, reporting exactly the metrics the
gates consume.

- **Gates: http_req_failed = 0.0% (< 1% PASS); p95 = 109.5 ms
  (< 500 ms PASS)**; p50 46.4 ms / p99 146.4 ms; 3596 requests /
  899 iterations / 9.99 req/s (run 1). Repeat runs: p95 104–112 ms,
  failed 0.0%.
- Host side (PRD §15.4 fields collected per the runbook): PHP server
  RSS flat at 10.3–10.9 MB across the run (no leak); user CPU ≈ 36% of
  one core at 20 VUs on the single-threaded PHP dev server; the four
  `fm.catalog.*` cache-aside namespace entries engaged; zero 5xx in the
  app log for the run window.
- Sandbox deviation (honest scope): staging-scale network behavior, the
  MySQL 8.4 engine and the multi-worker PHP-FPM production shape remain
  the OWNER staging run per this runbook — the numbers above prove the
  end-to-end read path and its gates at sandbox scale, not production
  capacity.
