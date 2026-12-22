# Agent Execution Plan — Ordered Work Queue

The queue is deliberately evidence-first. Do not execute every item in one giant PR.

## W0 — Reconcile baseline (docs-only)

- Fetch current `main`, latest workflow run, latest commit.
- Reconcile README banner, PROGRESS, CHECKPOINTS, WAV-01 packet, CI artifact counts.
- Clarify Promotion scope: coupon core in MVP; campaign/referral/affiliate remain deferred.
- Clarify Engagement is post-MVP placeholder; do not mark as broken MVP.
- Ensure old audit matrices are marked superseded by the current implementation evidence.
- Output: baseline snapshot with SHA, run ID, tests/assertions, migration counts, open owner actions.

Acceptance: all status docs cite same latest evidence and evidence tier; no stale count/commit.

## W1 — Security harness (test-only / CI)

- Inventory existing security tests before writing duplicates.
- Add negative-path coverage from `SECURITY-HARNESS.md`.
- Add dedicated security CI step or job; use deterministic local fakes.
- Upload reports with `if: always()` while preserving failure semantics.
- Add expiry/owner for any security exception.

Acceptance: tests fail when controls are deliberately disabled in a controlled test; CI green on new commit; no live provider dependency.

## W2 — Storefront read-path / pagination audit

For each storefront list/detail:
`route → filter → controller → query → read repository → DTO/ViewModel → view → JS beacon/cache`.

Verify:
- page >= 1; perPage default and max enforced server-side.
- stable order with unique tie-breaker (e.g. created_at DESC, id DESC).
- count query uses same filters and owner/visibility scope.
- filters/sort are allowlisted and normalized.
- no unbounded `SELECT *`, N+1, per-row storage/permission calls.
- cache keys include all relevant query dimensions; writes invalidate correct namespace.
- cache never stores private, user-specific, payment, entitlement or finance state.
- analytics beacon fires once per intended interaction; failures cannot break page rendering.
- empty/loading/error/invalid-page behavior is deterministic.
- tests for page 1, last page, out-of-range, malformed, huge page, max page size, equal timestamps, filter combinations, anonymous vs buyer/creator.

Acceptance: query budget and EXPLAIN tests on critical paths; traceability updated.

## W3 — Asset production integration

- Keep local/fake scanner for deterministic tests only.
- Integrate real private S3-compatible object storage and real AV scanner only after owner selects providers/credentials.
- Add integration tests with provider sandbox or controlled test bucket.
- Fail closed on scanner timeout/error/unavailable.
- Validate quarantine, object ownership, signed URL TTL, log redaction.

Acceptance: owner-run evidence from staging; remove unsafe posture acknowledgment only after all guards pass.

## W4 — Payment / Finance / License closure

- Do not choose provider, currency, commission, payout, refund, revocation, tax or license taxonomy on agent authority.
- Create decision request with alternatives and consequences; wait for PO approval.
- Implement only accepted ADR decisions.
- Test replay, amount/currency mismatch, duplicate event, refund partial/full, ledger balancing, entitlement state transition, payout idempotency.
- External gateway provider sandbox evidence is separate from fake gateway unit tests.

Acceptance: all relevant DEC entries accepted; provider sandbox evidence; reconciliation and audit trail verified.

## W5 — Settings persistence verification

- Trace admin settings route/controller/service/repository/package storage/migration.
- Verify typed schema, allowlist, validation, atomic update, versioning/audit, cache invalidation, secret exclusion.
- Secrets stay in environment/secret manager, not ordinary settings table/UI.
- Add integration tests against MySQL-backed settings persistence.

Acceptance: GET reflects persisted value after process restart; invalid value rejected; unauthorized update denied; audit entry recorded; cache invalidated.

## W6 — Owner WAV-01 staging

- Deploy exact reviewed SHA to staging.
- Run staging load test with representative data and capture p50/p95/p99, errors, req/s, CPU, DB and cache.
- Perform MySQL backup/restore rehearsal quarterly using runbook; verify gate and smoke after restore.
- Install cron and observe first 24h.
- Run production post-migration gate and smoke per runbook.
- Owner signs WAV-01 only after evidence attached.

Acceptance: owner-verified evidence recorded; do not substitute sandbox/SQLite rehearsal for MySQL staging evidence.
