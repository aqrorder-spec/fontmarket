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
