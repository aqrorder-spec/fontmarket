# HARN-11 Residual Remediation & 28-Module Re-audit — H11-T06

**Repository:** `aqrorder-spec/fontmarket`  
**Baseline to re-verify:** `0648c5300f988c8fd9a97dc70b04598dc71d7a43`  
**Finding:** H11-R1 — negative-control false-positive risk  
**Priority:** P2  
**Status:** OPEN — specification only; no repository changes made

> **2026-12-28 update:** Added a repository-wide evidence-based re-audit of the 28-module SSOT and Marketplace Operating Mode architecture in §13. The HARN-11 T06 scope and its OPEN status are preserved. This document update changes no repository code.

## 1. Executive decision

Implement the remaining HARN-11 T06 scope: classify negative-control failures by cause and prove the classifier with deterministic test fixtures.

The current HARN-09 proof has stronger state evidence (MinIO health, initializer state, `StartedAt`, marker, and bucket side effect). However, a bounded Compose invocation can still time out or fail for an unrelated reason. A nonzero exit code is not causal evidence that `service_healthy` withheld the initializer.

This work order is intentionally narrow:
- Add a deterministic classifier for negative-control outcomes.
- Add fixtures for expected dependency blocking and unrelated failures.
- Allow PASS only for the fully evidenced expected dependency-gate outcome.
- Persist machine-readable diagnostics for every classification.

This does **not** prove the MinIO healthcheck. HARN-09 remains OPEN until its exact-pinned-image runtime matrix and owner-side evidence are complete.

## 2. Current finding

| Attribute | Detail |
|---|---|
| Finding | H11-R1 — negative-control false-positive risk |
| Priority | P2 |
| Affected area | HARN-09 proof script, classifier, tests and evidence |
| Risk | Timeout, daemon/image failure, invalid Compose, or unrelated error may resemble an expected dependency block |
| Required result | Only a fully evidenced dependency-gate block may PASS |
| Release effect | HARN-09 remains OPEN |

Before implementation, re-check current HEAD, worktree status, and actual source. Do not rely on line numbers in this document if the repository has advanced.

## 3. Scope and frozen surfaces

### Allowed paths
- `scripts/harness/harn09-compose-proof.sh`
- `scripts/harness/harn09-manifest.py`
- `scripts/harness/tests/harn09-proof-hardening-tests.sh`
- A narrowly scoped fixture/helper under `scripts/harness/tests/`, if needed
- `.github/workflows/harness-harn09.yml` only if needed to run tests or upload evidence
- Append-only HARN-09/HARN-11 audit and plan documentation

### Forbidden
- Do not modify HARN-01..08 implementation, tests, workflows, or evidence.
- Do not change MinIO/`mc` image pins or `["CMD", "mc", "ready", "local"]`.
- Do not change `service_healthy` semantics or weaken dependencies.
- Do not alter ClamAV/Mailpit behavior, ports, volumes, or healthchecks.
- Do not substitute mocks for the live runtime proof.
- Do not map skipped, blocked, timed-out, or inconclusive tests to PASS.
- Do not request, paste, or commit production/registry credentials.
- Do not use global Docker cleanup or touch a developer's default Compose project.
- Do not expand into Asset–S3 M11–M15 or application/schema changes.

## 4. Required classifier outcomes

The classifier must return exactly one terminal outcome:

| Outcome | Meaning | Matrix status |
|---|---|---|
| `PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY` | All preconditions hold; MinIO is unhealthy; Compose withheld initializer; no execution or bucket side effect; diagnostics support the expected dependency gate | PASS |
| `FAIL_INITIALIZER_STARTED` | Initializer entered running/exited/dead state or has a non-zero `StartedAt` | FAIL |
| `FAIL_UNRELATED_COMPOSE_ERROR` | Compose failed for a reason not proven to be the expected dependency gate | FAIL |
| `FAIL_DAEMON_OR_IMAGE_ERROR` | Docker daemon, image acquisition, or container creation failed | FAIL |
| `INCONCLUSIVE_TIMEOUT` | Timed command or observation window expired before causal result was established | INCONCLUSIVE |
| `INCONCLUSIVE_MISSING_EVIDENCE` | Required evidence is absent or contradictory | INCONCLUSIVE |

Unknown inputs must never default to PASS.

### PASS predicate

PASS is permitted only if all conditions hold:

1. Compose configuration validation succeeded before the negative run.
2. Project and generated container names are valid and invocation-unique.
3. Required images were available before the timed `up`; pull failures are not dependency evidence.
4. MinIO was created and observed `unhealthy` within the bound.
5. Initializer exists and remains `created` throughout the observation window.
6. Initializer `StartedAt` is the Docker zero value/empty value.
7. No initializer entrypoint marker exists.
8. Independent bucket probe completed and found no bucket side effect.
9. Compose invocation did not time out.
10. Captured diagnostics do not indicate daemon, image, config, network, or other unrelated failure.
11. Evidence is complete and internally consistent.

If any condition fails, PASS is forbidden.

### Exit-code rules

- `0`: never sufficient for PASS; inspect actual state.
- `124`: classify as `INCONCLUSIVE_TIMEOUT` when emitted by the configured timeout tool.
- `137`, `143`, or other signal-derived status: never infer dependency blocking; classify from explicit evidence or return INCONCLUSIVE.
- `125`, `126`, `127`: command/runtime invocation failure; never PASS.
- Any other nonzero: not sufficient for PASS; require causal evidence.

Confirm the runner's timeout implementation and version rather than assuming GNU-specific behavior. Record it in evidence.

## 5. Test-first plan

Write tests first and record RED evidence against the current implementation. The RED phase must demonstrate that the current behavior cannot distinguish the failure classes below.

| Test | Fixture / condition | Expected result |
|---|---|---|
| H11-T06-01 classifier contract | Expected gate, timeout, daemon, image, config, initializer-started, missing and unknown evidence | Exact documented outcome; unknown never PASS |
| H11-T06-02 timeout regression | Timeout exit (including 124), unhealthy MinIO, initializer still created, no marker/bucket | `INCONCLUSIVE_TIMEOUT` |
| H11-T06-03 daemon unavailable | Daemon unavailable before run or during observation | `FAIL_DAEMON_OR_IMAGE_ERROR` or `INCONCLUSIVE_MISSING_EVIDENCE` |
| H11-T06-04 image/container failure | Pull denied, image missing, container creation failure | `FAIL_DAEMON_OR_IMAGE_ERROR` |
| H11-T06-05 invalid Compose | `compose config --quiet` fails before `up` | `FAIL_UNRELATED_COMPOSE_ERROR`; do not start runtime lane |
| H11-T06-06 initializer starts then exits | Initializer enters running/exited/dead or has nonzero `StartedAt` | `FAIL_INITIALIZER_STARTED` |
| H11-T06-07 expected dependency gate | Valid config, images ready, daemon healthy, MinIO deliberately unhealthy, initializer withheld, no marker/bucket | `PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY` |
| H11-T06-08 missing/contradictory evidence | Missing inspect, missing health, conflicting marker/state, unavailable bucket probe | `INCONCLUSIVE_MISSING_EVIDENCE`, unless execution is positively proven |
| H11-T06-09 manifest integration | Persist every classifier result through current manifest API | Correct PASS/FAIL/BLOCKED/NOT_RUN; release gate OPEN |
| H11-T06-10 shell integration | Exit preservation, output capture, quoting, cleanup, signals and timeout | Correct status; cleanup only invocation-owned projects |

The expected unhealthy-dependency fixture must be the **only** fixture that returns the PASS outcome.

## 6. Fixture and classifier design

Prefer a small fixture format consumed by a pure deterministic classifier. Example input:

```json
{
  "case_id": "timeout-with-unhealthy-minio-and-created-init",
  "compose_config_valid": true,
  "images_ready": true,
  "daemon_available": true,
  "command": {
    "exit_code": 124,
    "timed_out": true,
    "duration_seconds": 90
  },
  "minio": {
    "container_exists": true,
    "state": "running",
    "health": "unhealthy"
  },
  "initializer": {
    "container_exists": true,
    "state": "created",
    "started_at": "0001-01-01T00:00:00Z",
    "entrypoint_marker": false
  },
  "bucket_probe": {
    "completed": true,
    "bucket_exists": false
  },
  "diagnostics": {
    "compose_error_class": "timeout"
  }
}
```

Adapt the shape to repository conventions. Avoid creating a generic framework for one classifier.

Separate responsibilities:

1. **Evidence collection:** shell/Docker gathers command status, elapsed time, Compose output, inspect state, health logs, marker and bucket probe.
2. **Classification:** a pure function consumes normalized evidence and returns outcome plus reason codes.

The classifier must not execute shell commands, call Docker, access the network, or infer state from untrusted free-form text alone. Error strings may support classification but must not be the sole basis for PASS.

Suggested stable reason codes:
- `EXPECTED_UNHEALTHY_DEPENDENCY`
- `TIMEOUT`
- `DOCKER_DAEMON_UNAVAILABLE`
- `IMAGE_PULL_DENIED`
- `IMAGE_NOT_FOUND`
- `COMPOSE_CONFIG_INVALID`
- `INITIALIZER_STARTED`
- `INITIALIZER_MARKER_PRESENT`
- `BUCKET_SIDE_EFFECT_PRESENT`
- `MINIO_HEALTH_MISSING`
- `INITIALIZER_STATE_MISSING`
- `BUCKET_PROBE_UNAVAILABLE`
- `CONTRADICTORY_EVIDENCE`
- `UNKNOWN_COMPOSE_FAILURE`

## 7. Evidence contract

Every negative-control execution must produce a machine-readable record containing at least:

- `schema_version`, `run_id`, `project`, `case_id`
- `started_at_utc`, `finished_at_utc`, `duration_seconds`
- `compose_config_valid`, `images_ready`, `daemon_available`
- `command_exit_code`, `timed_out`
- `minio_state`, `minio_health`
- `initializer_state`, `initializer_started_at`, `initializer_marker_present`
- `bucket_probe_completed`, `bucket_exists`
- sanitized Compose diagnostics or a diagnostics artifact reference
- `outcome`, `reason_codes`, `assertions`, `result`

Never upload registry passwords, tokens, authorization headers, or secret environment values.

## 8. CI behavior

- Run pure classifier tests on every HARN-09 workflow execution, regardless of registry access.
- Preserve the existing static Compose contract assertions.
- Keep live matrix execution gated by actual registry access.
- If registry access is denied, record runtime as BLOCKED with `REGISTRY_ACCESS_DENIED`; do not run the live negative control and do not mark it PASS.
- When live runtime executes, use the same classifier and evidence schema as fixture tests.
- Keep whole-directory evidence upload and fail-closed artifact policy.
- Summary must distinguish classifier tests, static contract, registry access, live matrix status, and release gate.
- CI must never emit `VERIFIED`; owner-side drill evidence is still required.

## 9. Acceptance criteria

H11-T06 is complete only when:

1. Tests were committed/run RED before implementation and the failure is documented.
2. H11-T06-01..10 pass after implementation.
3. Timeout cannot produce PASS.
4. Daemon, image, config, and initializer-started fixtures cannot produce dependency-gate PASS.
5. Missing/contradictory evidence cannot produce PASS.
6. Only the fully evidenced expected dependency fixture returns `PASS_BLOCKED_BY_UNHEALTHY_DEPENDENCY`.
7. Live negative-control path uses the same classifier as fixture tests.
8. Manifest and summary preserve PASS/FAIL/BLOCKED/NOT_RUN distinctions.
9. RF-01..RF-03 regression tests remain green.
10. Existing static Compose assertions remain unchanged and green.
11. HARN-01..08 paths remain untouched.
12. Image pins, healthcheck, Compose dependency, application and schema remain unchanged.
13. CI is green and its artifact has been inspected.

### Required closure wording

> H11-T06 classifier and failure fixtures: FIXED-CI / AGENT-SIDE COMPLETE. HARN-11 proof-infrastructure remediation is complete for the classified failure modes. HARN-09 runtime remains OPEN until the exact pinned image matrix and owner-side evidence are completed.

Do not mark HARN-09 CLOSED as a result of this work.

## 10. Required execution report

The coding agent must report:

```text
Baseline HEAD:
Worktree status:
Changed paths:
H11-T06 tests RED evidence:
H11-T06 tests GREEN evidence:
RF-01..RF-03 regression:
Static Compose contract:
Workflow run IDs:
Artifact ID and inspection result:
Negative-control fixture outcome table:
HARN-01..08 frozen-path diff:
Image pins unchanged:
Healthcheck unchanged:
Production credentials used: NO
HARN-11 disposition:
HARN-09 runtime disposition:
Remaining blockers:
```

Include exact commands, exit codes, workflow links, commit SHAs, and artifact IDs. Never report skipped tests as executed.

## 11. Production and credential boundary

No production credentials are required or authorized.

- Do not ask the owner to paste credentials into chat.
- Do not commit registry credentials.
- If the owner enables CI live proof, use the approved repository secret mechanism.
- If registry access remains denied, run pure tests and static checks, record the live matrix BLOCKED, and leave HARN-09 OPEN.
- No production S3, payment, bank, Cloudflare, or deployment operation is in scope.

## 12. Pre-implementation disposition

| Item | Current status |
|---|---|
| RF-01 run-scoped container isolation | FIXED-CI |
| RF-02 dependency state evidence | Implemented; live runtime registry-gated |
| RF-03 machine-readable evidence manifest | FIXED-CI |
| H11-R1 / H11-T06 failure classification | OPEN |
| HARN-09 static Compose contract | PASS |
| HARN-09 exact-pinned-image runtime proof | OPEN / BLOCKED BY REGISTRY ACCESS |
| HARN-01..08 | CLOSED / FROZEN |
| Asset–S3 M11–M15 | AGENT-SIDE COMPLETE; production verification pending |

**This file is a work order only.** It does not claim H11-T06 has been implemented, tested, committed, or closed.


---

# 13. Repository-wide Re-audit — 28 Domain Modules

**Audit update:** 2026-12-28  
**Repository:** `aqrorder-spec/fontmarket`  
**Branch:** `main`  
**Audited HEAD:** `0648c5300f988c8fd9a97dc70b04598dc71d7a43`  
**Architecture source:** `global_architecture_production_readiness_source_of_truth_28_modules.md`  
**Operating-model source:** `MARKETPLACE-OPERATING-MODE-ARCHITECTURE.md`

## 13.1 Executive result

This section extends the HARN-11-T06 work order into a repository-wide, evidence-based inventory against the 28-module architecture.

| Measure | Result | Interpretation |
|---|---:|---|
| Domain modules required by SSOT | 28 | Target architecture |
| Module roots found under `modules/` | 18 | Repository currently has 18 explicit module boundaries |
| Explicit module roots found | 18/28 | Includes Engagement, which is implemented; old `MISSING` audit rows are stale |
| Target domains without a matching standalone module root | 10/28 | No matching domain root found in the current Git tree; some cross-cutting primitives may exist elsewhere |
| Main CI workflow | SUCCESS | Run `52173695775` on audited HEAD |
| HARN-09 workflow | SUCCESS (workflow only) | Run `52173695797`; live proof matrix step was SKIPPED |
| Schema Contract Matrix | SUCCESS | Run `52169951607` on ancestor commit `2d9ae3ad8f9a86e095fc10a2dd4ac6f46d28c886`; MariaDB 11.4, MySQL 8.4, and parity jobs green |
| HARN-11 T06 | OPEN | No evidence in this audit that the residual classifier remediation was implemented |
| Production / owner verification | OPEN | CI and mock/local evidence are not production verification |

**Important distinction:** “No standalone module root found” is not the same as proving that absolutely no related code exists. A few concerns are partially represented by shared infrastructure or another module. The audit records those as *partial/cross-cutting evidence*, not as a complete domain module.

### Evidence links

- Main CI: https://github.com/aqrorder-spec/fontmarket/actions/runs/52173695775
- HARN-09: https://github.com/aqrorder-spec/fontmarket/actions/runs/52173695797
- Schema Contract Matrix: https://github.com/aqrorder-spec/fontmarket/actions/runs/52169951607
- Repository: https://github.com/aqrorder-spec/fontmarket
- Existing module completion matrix: `docs/audit/MODULE-COMPLETION-MATRIX.md`
- Existing module evidence CSV: `docs/audit/implementation/MODULE-EVIDENCE.csv`
- Decision ledger: `docs/SDD_LEDGER.md`
- Owner checklist: `docs/audit/OWNER-VERIFICATION-CHECKLIST.md`

## 13.2 Method and confidence boundary

The audit compared:

1. The 28 domain names and responsibilities in the uploaded Global Architecture SSOT.
2. The operating-mode and capability requirements in the uploaded Marketplace Operating Mode architecture.
3. The recursive Git tree at the audited HEAD.
4. The current module evidence and completion matrices in the repository.
5. Relevant SDD Ledger / ADR owner decisions.
6. Current workflow conclusions and the HARN-09 job-step disposition.

This pass is a **repository-wide inventory and evidence reconciliation**. It is not represented as a completed line-by-line audit of every controller branch, repository query, SQL statement, migration rollback, browser interaction, or production provider. Those deeper checks are listed as agent-side work items below.

### Status vocabulary used in this section

- `PRESENT — CI EVIDENCE`: module root and implementation/test evidence exist; current CI is green. This is not owner-verified or production-ready.
- `PRESENT — BLOCKED`: module root exists, but business policy, production integration, or verification gates remain open.
- `PARTIAL / CROSS-CUTTING`: some related code exists in shared infrastructure or another module, but the target domain boundary and complete workflow are not evidenced.
- `NO MODULE ROOT FOUND`: no matching standalone module root or obvious domain-specific implementation path was found in the audited tree.
- `OWNER DECISION REQUIRED`: agent must not invent policy or business semantics.
- `PRODUCTION VERIFICATION REQUIRED`: requires a staging/production drill; mocks and CI do not close it.

## 13.3 Actual module-root inventory

The following 18 module roots were found under `modules/`. File and test counts are tree-inventory counts, not claims that every test was executed individually.

| Existing module | Files under module root | Module migrations | Module-specific test files | Initial status |
|---|---:|---:|---:|---|
| Admin | 36 | 1 | 7 | PRESENT — CI EVIDENCE |
| Analytics | 39 | 1 | 11 | PRESENT — CI EVIDENCE |
| Asset | 149 | 5 | 46 | PRESENT — BLOCKED by live infrastructure proof |
| Cart | 48 | 1 | 6 | PRESENT — CI EVIDENCE |
| Catalog | 135 | 4 | 29 | PRESENT — CI EVIDENCE |
| Checkout | 56 | 3 | 10 | PRESENT — CI EVIDENCE |
| Creator | 55 | 1 | 7 | PRESENT — CI EVIDENCE |
| Delivery | 57 | 2 | 10 | PRESENT — CI EVIDENCE |
| Engagement | 76 | 3 | 13 | PRESENT — CI EVIDENCE; old MISSING disposition superseded |
| Finance | 110 | 4 | 18 | PRESENT — BLOCKED by owner policy / transfer verification |
| Identity | 55 | 3 | 9 | PRESENT — CI EVIDENCE |
| License | 64 | 2 | 8 | PRESENT — BLOCKED by policy decisions |
| Notification | 49 | 1 | 8 | PRESENT — BLOCKED by SMTP production proof |
| Order | 69 | 2 | 7 | PRESENT — CI EVIDENCE; refund policy open |
| Payment | 140 | 7 | 27 | PRESENT — BLOCKED by PayPal / IDR owner verification |
| Promotion | 46 | 1 | 4 | PRESENT — CI EVIDENCE for coupon core |
| Search | 32 | 0 | 8 | PRESENT — CI EVIDENCE; relevance/performance staging gate |
| Settings | 25 | 0 | 5 | PRESENT — PARTIAL; marketplace operating-mode control plane not evidenced |

The tree contains 18 module roots, not 28. The module roots are: `Admin`, `Analytics`, `Asset`, `Cart`, `Catalog`, `Checkout`, `Creator`, `Delivery`, `Engagement`, `Finance`, `Identity`, `License`, `Notification`, `Order`, `Payment`, `Promotion`, `Search`, and `Settings`.

## 13.4 Master 28-module gap matrix

The “Agent-side” column describes work that can be executed and proven in the repository without production credentials. The “Owner-side” column contains decisions, policy approvals, or live operational evidence that cannot be fabricated by an implementation agent.

| # | SSOT module | Repository status | Agent-side gap / next action | Owner-side gap / required decision |
|---:|---|---|---|---|
| 1 | Identity | PRESENT — CI EVIDENCE | Complete source-level review of token consume concurrency, session invalidation, privileged MFA enrollment/challenge, recovery and rate-limit coverage. Existing MFA evidence is policy-unit level, not end-to-end enrollment proof. | Verify staging cookie/header/session posture; decide privileged MFA policy/provider and complete real SMTP verification for verification/reset email. |
| 2 | Catalog | PRESENT — CI EVIDENCE | Trace all public/creator/admin read and write paths; verify every visibility transition invalidates the correct cache namespaces; complete pagination/filter/sort/EXPLAIN audit across all list endpoints. | Approve moderation operating procedure and verify real storefront pagination/cache behavior under staging traffic. |
| 3 | Search | PRESENT — CI EVIDENCE | Audit MySQL FULLTEXT query, currency-aware price filter/sort, stable ordering, index coverage, empty/edge query behavior, and fallback behavior. Tests over fake adapters are not proof of production relevance. | Review relevance and ranking quality on representative font catalog data; approve search performance target and staging load result. |
| 4 | Engagement | PRESENT — CI EVIDENCE | Keep scope aligned to ADR-0026: verified-purchase reviews, moderation/report workflow and owner wishlists. Audit all direct-route/IDOR, pagination and moderation permission paths. Do not add social follow/feed without a new scope decision. | Complete first live moderation exercise, grant/verify `engagement.reviews.moderate`, and approve production moderation ownership and policy. |
| 5 | Content / Blog | NO MODULE ROOT FOUND | Create a dedicated Content domain only after discovery confirms no equivalent implementation: article, type specimen showcase, landing page, slug uniqueness, HTML sanitizer, scheduled publishing, SEO metadata, cache invalidation, routes, persistence and security tests (`CNT-001/002`). | Approve editorial roles, content lifecycle, publication/review policy, SEO ownership, takedown/retention rules and allowed embed/media policy. |
| 6 | Localization / Multi-Currency | NO MODULE ROOT FOUND; partial money/currency primitives exist | Build locale resolution, translation catalog/fallback, FX provider port, versioned `fx_rate_snapshots`, deterministic rate lock at checkout, rounding and ledger reconciliation tests. `SupportedCurrencies` alone is not a Localization domain. | Decide default currency (`DEC-008`), supported locales, FX source/freshness and conversion policy. Resolve `DEC-IDR-PAYMENT-ROUTE` for PayPal's unsupported IDR route; do not invent conversion or fallback. |
| 7 | Creator | PRESENT — CI EVIDENCE | Audit application state transitions, row locks, profile ownership, payout-profile encryption, and cross-module contract with Finance. Add/complete KYC workflow only after policy is supplied. | Decide KYC requirements and verification operator (`DEC-014`); align creator onboarding and payout eligibility with Finance policy. |
| 8 | Asset | PRESENT — BLOCKED | M11–M15 are recorded as agent-side complete in the latest Asset–S3 workstream; preserve those closures. Re-run current local proof and ensure WOFF2 toolchain pin/license, cleanup recovery, preview and manifest regression remain covered. HARN-09 live MinIO exact-image matrix remains blocked/skipped. | Production proof remains required for private S3 bucket/IAM/BPA/versioning, real ClamAV/EICAR/outage drill, CDN/Cloudflare topology/CORS/cache/browser font loading, staging load/cost, and exact-pinned-image MinIO proof. Never request credentials in chat. |
| 9 | Services Marketplace | NO MODULE ROOT FOUND | Design and implement service gigs, custom briefs/proposals, immutable `service_contract_snapshot`, milestones, revision cap, escrow integration contracts, deliverable-to-Asset flow, IP/license issuance and dispute-safe auto-release. Add state-machine, concurrency, ledger and end-to-end local tests. | Approve service categories, scope/revision/timeline rules, IP assignment/buyout terms, escrow release SLA, dispute resolution, cancellation/refund and tax treatment. |
| 10 | Cart | PRESENT — CI EVIDENCE | Audit atomic quantity upsert, price revalidation at checkout, TTL cleanup race, ownership, coupon interactions and MySQL/MariaDB concurrency/EXPLAIN evidence. | Approve cart expiry/abandoned-cart policy and verify repricing/concurrency behavior on staging-like database/load. |
| 11 | Promotion | PRESENT — CI EVIDENCE for coupon core | Keep coupon core separate from Marketing. Audit reservation/rollback under concurrent checkout, currency match, redemption uniqueness and coupon snapshot immutability. Campaign/affiliate features are not proven by coupon CRUD. | Approve first live coupon rules, discount limits, eligible products/licenses, stacking, funding source and campaign launch controls. |
| 12 | Marketing | NO MODULE ROOT FOUND | Implement attribution/session capture, UTM/referral/affiliate tracking, campaign and lead capture contracts, PII-minimized storage, paid/completed commission eligibility, refund reversal, consent guards and tests. Do not duplicate Promotion coupon logic. | Approve affiliate model/commission rate, attribution window, referral terms, campaign consent/privacy policy, fraud rules and payout linkage (coordinate with `DEC-010/011`). |
| 13 | Checkout | PRESENT — CI EVIDENCE | Audit complete checkout state machine, deterministic idempotency, coupon reservation, currency/tax snapshot extension points, retry/replay and no-partial-write behavior. Guest checkout is currently the safe authenticated-only subset. | Ratify guest checkout (`DEC-009`); decide default currency (`DEC-008`) and payment route for IDR before enabling affected orders. |
| 14 | Order | PRESENT — CI EVIDENCE | Audit all state transitions, expiry/cancel races, order snapshots, partial/full refund interactions, outbox and entitlement side effects. Preserve one serialization point and immutable history. | Ratify refund/cancellation/revocation policy (`DEC-012`) and customer-facing policy/exception handling. |
| 15 | Payment | PRESENT — BLOCKED | Audit provider capability preflight, server-side capture, webhook signature verification, event uniqueness, refund identity/retry/reconciliation and transaction boundary. Keep mock tests explicitly labelled MOCK. | Run PayPal sandbox approval/capture/webhook/refund/reconciliation drills; securely provision values through secret manager. Decide IDR route (`DEC-IDR-PAYMENT-ROUTE`); no production credentials in chat. |
| 16 | Finance | PRESENT — BLOCKED | Continue repository-level double-entry/conservation, settlement/refund allocation, retry recovery, payout claim/lease, reconciliation and idempotency audit. Verify every ledger mutation has unique business anchor and balanced debit/credit. | Decide default currency, commission model (`DEC-010`), payout schedule/minimum/hold/provider (`DEC-011`), KYC dependencies (`DEC-014`), tax treatment and refund policy (`DEC-012`). External payout transfer/reconciliation stays open until owner/provider verification. |
| 17 | Tax / Compliance | NO MODULE ROOT FOUND | Implement tax jurisdiction/rule ports, tax profile data, calculation snapshots at checkout, invoice records, tax liability ledger mapping, creator tax documentation workflow and deterministic tests. Do not infer legal rates or filing obligations. | Approve operating jurisdictions, tax registrations/nexus, VAT/GST/PPN treatment, invoice requirements, W-8/W-9 applicability, retention and compliance ownership with qualified tax/legal review. |
| 18 | License | PRESENT — BLOCKED | Audit license-template versioning, order-time immutable license snapshot, per-tier format/style pack filtering, entitlement lifecycle, IP transfer certificate and revocation side effects. | Ratify license taxonomy/terms (`DEC-013`) and refund/revocation/dispute policy (`DEC-012`). Do not invent legal grant language or custom-service IP ownership. |
| 19 | Delivery | PRESENT — BLOCKED | Audit one-time grant issue/redeem concurrency, expiry, digest-only storage, entitlement re-check, streaming bounds, pack manifest consistency and refund revocation. Keep tests distinct from real S3 verification. | Run staging drill against private S3: authorized download, replay/second redemption, expiry, revoked entitlement and large-pack behavior. |
| 20 | Support / Dispute | NO MODULE ROOT FOUND | Implement ticket lifecycle, actor/ownership scope, assignment, evidence, SLA timers, dispute state machine, escalation, audit trail and explicit contracts to Order/Payment/Services Marketplace/Finance. Dispute opening must freeze service escrow auto-release. | Approve support roles, SLA/coverage, evidence retention, dispute outcomes, chargeback handling, refund authority and escalation policy. |
| 21 | Integration Hub | NO MODULE ROOT FOUND | Implement connector registry, encrypted credential references/vault adapter, inbound HMAC + timestamp/replay protection, outbound signed delivery, idempotency, SSRF protection, timeout, retries, circuit breaker and audit. External Integration Plan documentation is not an Integration Hub implementation. | Approve allowed providers/connectors, data-sharing purpose, retention/consent, credential provisioning/rotation owner, webhook endpoint ownership and vendor contracts. |
| 22 | Developer / Public API | NO MODULE ROOT FOUND | Implement versioned API routes, hashed scoped API keys/PAT, OAuth2 only if required, quota/rate limit, idempotency, error envelope, audit and license-verification endpoint. Test scope escalation and token revocation. | Approve public API product policy, partner onboarding, scope catalog, quotas, SLA, support/security disclosure and developer terms. |
| 23 | Notification | PRESENT — BLOCKED | Audit template sanitization, outbox claim/retry/idempotency, DLQ/replay contract, template preview sandbox and event-to-template mapping. Current fake/null transport tests do not prove deliverability. | Configure SMTP provider through secret manager; verify sender domain SPF/DKIM/DMARC, delivery, bounce/complaint handling and production queue observation. |
| 24 | Automation | NO MODULE ROOT FOUND | Implement immutable default website workflows and a declarative custom-rule engine (JSON AST only, no `eval`, arbitrary PHP or raw SQL), trigger/action allowlists, idempotency `(workflow_id,event_id)`, safe override/disable, cooldown and SSRF guards. | Approve default workflow catalog, message cadence/quiet hours, permitted actions, who can publish rules, override governance and consent requirements. |
| 25 | Analytics | PRESENT — CI EVIDENCE | Audit event taxonomy coverage across storefront and business flows, PII allowlist/scrubbing, deduplication, consent integration, retention windows and aggregate consistency. Existing dashboard/funnel/recorder tests do not prove every required event is emitted in real journeys. | Approve analytics consent/legal basis, retention period, attribution definitions, report metrics and access to sensitive aggregates. |
| 26 | Operations | NO MODULE ROOT FOUND; operational primitives are cross-cutting | Inventory existing `app/Commands`, scheduler tasks, health/readiness endpoints, queue and harness before creating a module. Implement missing liveness/readiness checks, scheduler heartbeat, DLQ inspection/replay with RBAC, safe maintenance/drain, metrics, alerting and runbooks. | Approve on-call ownership, alert thresholds, incident severity/SLA, maintenance windows, retention, backup/restore cadence and production monitoring responsibility. |
| 27 | Admin & Audit | PRESENT — CI EVIDENCE | Audit privileged mutation surfaces beyond the read/monitor-focused Admin module; verify every critical action has permission + audit event, pagination, redaction, valid JSON truncation and no secret leakage. | Approve admin role separation, maker-checker matrix, moderation and finance operator authority, audit retention and first live moderation exercise. |
| 28 | Settings | PRESENT — PARTIAL | Current Settings module provides a settings catalog/service and generic admin settings routes. Implement or integrate versioned marketplace configuration, code-defined capability registry, resolver/guard, config publication, optimistic concurrency, audit/outbox, cache propagation and safe transition preflight. | Confirm initial active mode (`SINGLE_VENDOR` or `MULTI_VENDOR`), capability defaults, seller onboarding/ownership policy, transition approvers and accepted operational risk. |

## 13.5 The ten missing domain boundaries — required implementation backlog

These are the ten target domains for which no standalone root was found in the audited Git tree:

1. `Content`
2. `Localization`
3. `Services Marketplace`
4. `Marketing`
5. `Tax / Compliance`
6. `Support / Dispute`
7. `Integration Hub`
8. `Developer / Public API`
9. `Automation`
10. `Operations`

Before creating any of them, run a read-only discovery against current `app/`, `modules/`, `Common`, routes, migrations, jobs, events and tests. Reuse existing contracts where they genuinely satisfy the domain requirement. Do not create duplicate outbox, audit, queue, money, storage or authorization infrastructure.

Suggested priority:
- **P0 — money/legal/domain blockers:** Localization/FX, Tax/Compliance, Services Marketplace escrow, Support/Dispute, Marketplace Operating Mode control plane, and the Marketing-to-Finance commission contract.
- **P1 — external platform surface:** Integration Hub, Developer/Public API, Operations control plane.
- **P1/P2 — growth/editorial:** Content/Blog and Automation. Priority depends on launch scope and approved owner decisions.

This priority is a recommended implementation order, not a claim that the owner has approved every feature for the initial release.

## 13.6 Marketplace Operating Mode — cross-cutting audit

The uploaded operating-mode architecture requires one shared marketplace implementation with two registered modes (`SINGLE_VENDOR`, `MULTI_VENDOR`), a code-defined capability registry, centralized capability resolution, separate authorization/domain invariants, controlled transitions, and credentialless testing.

### Repository evidence

- `modules/Settings` exists, with generic admin settings routes and service/catalog evidence.
- The audited Git tree contains no explicit `OperatingMode`, `CapabilityRegistry`, `MarketplaceConfiguration`, `MarketplaceModeTransition`, or `Marketplace` module paths.
- No dedicated marketplace mode/capability registry implementation was identified by the path inventory.
- The existing Settings implementation must not be treated as proof that mode transitions and capability enforcement exist.

### MOM checkpoint disposition

| Checkpoint | Scope | Current disposition | Agent-side acceptance |
|---|---|---|---|
| MOM-00 | Read-only discovery | OPEN — required first | Map settings, migrations, routes, permissions, service registration, cache, outbox, audit, seller code, jobs and tests |
| MOM-01 | Mode/capability registry | NOT EVIDENCED | Immutable mode value object; code-defined capability registry; dependency validation; unit tests |
| MOM-02 | Persistence/versioning | NOT EVIDENCED | Versioned config, overrides, transition records, idempotency, concurrency and additive migrations only where needed |
| MOM-03 | Resolver/enforcement | NOT EVIDENCED | Central resolver/guard used by HTTP, application use cases, workers, CLI, scheduler and event consumers |
| MOM-04 | Dynamic navigation | NOT EVIDENCED | Server-side page registry; mode/capability/permission projection; direct endpoint denial tests |
| MOM-05 | Single → Multi | NOT EVIDENCED | Preflight, impact report, maker-checker approval, idempotent execution, lock, outbox and postconditions |
| MOM-06 | Multi → Single | NOT EVIDENCED | Block active sellers, pending applications, owned products, unsettled balances, payouts, commissions, disputes and running jobs; safe disposition/recovery |
| MOM-07 | Cache/events/operations | NOT EVIDENCED | Version-aware cache, stale-event rejection, idempotent consumers, drift metrics and recovery |
| MOM-08 | Full regression | NOT EVIDENCED | Both modes, MySQL 8.4, MariaDB, security, performance, migration and evidence review |

### Owner-side decisions for Operating Mode

- Confirm the first deployment's active mode.
- Confirm which seller capabilities are in launch scope and their default states.
- Approve seller ownership, commission, settlement, payout and dispute policy before enabling multi-vendor financial capabilities.
- Approve maker-checker roles for mode transitions and critical capability changes.
- Approve the disposition policy for moving from multi-vendor back to single-vendor.

Do not add `seller_id` speculatively to every shared table. Do not implement mode changes as a direct update of `operating_mode`. Do not let menu visibility or feature flags substitute for application/domain enforcement.

## 13.7 Owner decision register — still open or requiring revalidation

The current SDD Ledger contains these decision items. Reconfirm their current status before any release; do not silently convert a code default into a business decision.

| Decision | Affected modules | Owner-side decision required |
|---|---|---|
| `DEC-008` default currency | Localization, Settings, Checkout, Payment, Finance | Select default currency; supported set IDR/USD is already recorded separately in ADR-0024 |
| `DEC-009` guest checkout | Checkout, Identity | Ratify authenticated-only or approve a guest checkout policy |
| `DEC-010` commission model | Marketing, Promotion, Finance, Services Marketplace | Commission basis, rate, funding and refund adjustment |
| `DEC-011` payout schedule/minimum/hold/provider | Creator, Finance | Schedule, minimum, hold, transfer provider, reconciliation responsibility |
| `DEC-012` refund/revocation policy | Order, Payment, Finance, License, Delivery, Support | Partial/full refund, entitlement revocation, dispute and recovery semantics |
| `DEC-013` license taxonomy | License, Catalog, Services Marketplace | License families, allowed formats, usage scope and IP transfer terms |
| `DEC-014` KYC | Creator, Finance | Required verification, provider/process, hold and payout eligibility |
| `DEC-IDR-PAYMENT-ROUTE` | Localization, Checkout, Payment, Finance | PayPal does not support IDR in the documented capability list; decide USD-only restriction, approved conversion/settlement policy, or another provider |
| Content/editorial policy | Content | Editorial roles, publication, moderation, takedown and SEO policy |
| Tax policy | Tax / Compliance, Finance | Jurisdictions, registration, tax calculation, invoicing and document obligations |
| Services policy | Services Marketplace, Asset, Payment, Finance, License, Support | Service scope, milestone acceptance, escrow SLA, IP ownership and dispute resolution |
| API/integration policy | Integration Hub, Public API | Approved connectors, API consumers/scopes, data-sharing, quotas, SLA and credential governance |
| Operating mode | Settings + all seller-sensitive domains | Initial mode, capability defaults, transition approvers and seller disposition rules |

The owner may make these decisions without sharing credentials. Credentials must remain in the approved secret manager or deployment environment.

## 13.8 Production verification register — must remain OPEN until real evidence

| ID | Domain(s) | Production/staging verification | Required evidence | Status |
|---|---|---|---|---|
| PV-01 | Payment | PayPal sandbox approve → server capture → verified webhook → reconciliation/refund | Sanitized transaction references, verified event rows, result and timestamp | OPEN |
| PV-02 | Payment / Localization | IDR route behavior | Owner decision + staging evidence matching the approved route | OPEN |
| PV-03 | Asset | Private S3 IAM/BPA/versioning, real ClamAV clean/EICAR/outage | Sanitized drill log, object state and scan rows | OPEN |
| PV-04 | Asset / Delivery | Real private S3 download, CDN/CORS/cache and browser font loading | Staging browser/network evidence and signed-grant behavior | OPEN |
| PV-05 | Asset / Harness | HARN-09 exact pinned-image runtime matrix | Registry-accessible live matrix artifact; no skipped case counted as pass | BLOCKED — registry access |
| PV-06 | Notification / Identity | SMTP deliverability, sender DNS, bounce/complaint | Sanitized provider delivery results and DNS checks | OPEN |
| PV-07 | Finance | Real payout transfer/reconciliation after provider/policy decision | Approved sandbox transfer and reconciled ledger evidence | BLOCKED — DEC-011 |
| PV-08 | Search / Catalog / Cart | Realistic staging catalog relevance, pagination and concurrency | Query plans, p95/load report, deterministic result checks | OPEN |
| PV-09 | Analytics | Consent and event coverage in real user journeys | Sanitized event trace and owner-approved retention/consent policy | OPEN |
| PV-10 | Operations | Backup/restore, scheduler, queue/DLQ, alerts, maintenance/drain | Timestamped runbook execution and owner sign-off | OPEN |
| PV-11 | All 28 | Staging smoke and production release | Per-module release checklist, environment/DB versions, SHA, evidence and approval | OPEN |

## 13.9 Audit documentation drift — corrective work

The repository contains audit artifacts whose claims do not consistently reflect the current code and the new 28-module SSOT:

1. `docs/audit/implementation/MODULE-EVIDENCE.csv` still reports Engagement as `MISSING`; current tree and ADR-0026 show a live module with routes, three migrations, application/domain/infrastructure code and tests.
2. `docs/audit/implementation/IMPLEMENTATION-LEVEL-AUDIT.md` retains an old audited commit and old module summary. It must be re-based to the current HEAD before being used as a current-state report.
3. `docs/audit/MODULE-COMPLETION-MATRIX.md` has a reconciled 18-module matrix, but it is not a 28-module completion matrix. It must be extended to include the ten additional target domains and the operating-mode control plane.
4. `docs/audit/MODULE-CREDENTIAL-REGISTER.md` is useful for secret names/ownership but must be updated for newly approved providers only after their adapters and policies exist. Never invent credential names for unimplemented adapters.
5. `docs/audit/MODULE-RELEASE-GATES.md`, `MODULE-FLOW-ACCEPTANCE.csv`, and `OWNER-VERIFICATION-CHECKLIST.md` must use the current baseline and distinguish agent-side CI evidence from owner-side verification.
6. Preserve historical status changes with `SUPERSEDED` notes and ADR references. Do not silently rewrite historical audit records.

## 13.10 Recommended execution sequence for the full module re-audit

### Wave A — Reconcile source of truth (documentation and inventory)

- Update the 28-module master inventory and the evidence CSV.
- Reconcile Engagement's ADR-0026 activation.
- Replace stale HEAD/CI run references in the audit pack.
- Add all ten missing domains as `NO MODULE ROOT FOUND` until discovery proves otherwise.
- Keep all module status ladders separate: authored, test-present, CI-verified, integration-verified, staging-verified, owner-verified and complete.

### Wave B — P0 shared domain and money-path gaps

- Localization / FX snapshot and default-currency boundary.
- Tax / Compliance snapshot and ledger liability contract.
- Services Marketplace escrow, milestone, IP/license and dispute contracts.
- Support / Dispute state machine and financial freeze behavior.
- Marketing commission attribution/refund reversal contract.
- Operating Mode registry/resolver/enforcement and transition preflight.
- Re-run financial consistency and schema-contract checks without production credentials.

### Wave C — P1 external platform and operations

- Integration Hub.
- Developer / Public API.
- Operations readiness, DLQ, scheduler, maintenance and runbooks.
- Notification/SMTP and Asset/Delivery live staging evidence (owner-run only).

### Wave D — P1/P2 storefront and growth

- Content / Blog.
- Automation DSL/default workflow catalog.
- Deeper Catalog/Search/Engagement/Analytics event and page-level audits.
- Cart/Checkout/Order/License/Delivery full negative-path and concurrency matrix.

### Required evidence for every module

Each module audit row must include:

```text
Module:
Target responsibility:
Repository root / cross-cutting path:
Routes and controllers:
Application commands / queries:
Domain entities / policies / invariants:
Repositories / adapters:
Migrations / tables / FK / unique / indexes:
Tests (unit / integration / feature / concurrency / security):
CI workflow + run ID + commit SHA:
Agent-side findings:
Owner-side decisions:
Production-only gaps:
Risk / severity:
Next remediation checkpoint:
Acceptance criteria:
Final status:
```

## 13.11 Non-negotiable audit guardrails

- Do not request, receive or paste production payment, bank, S3, CDN, SMTP, webhook or API credentials in chat.
- Use local providers, mocks and test secrets for agent-side work.
- A mock passing test is not a provider integration pass.
- A green workflow with a skipped runtime matrix is not a runtime pass.
- Do not mark a production gap closed without staging/production evidence and owner approval.
- Do not reopen frozen HARN-01..08 without new contradictory evidence and explicit authorization.
- Preserve HARN-09 registry gating and fail-closed evidence semantics.
- Do not change payment, finance, license, delivery, asset or historical data contracts merely to fit a new module.
- Do not add speculative seller ownership columns across shared tables.
- Prefer additive migrations, test-first changes and explicit cross-module contracts.
- No code, migration, CI workflow or production configuration was changed by this documentation audit.

## 13.12 Current disposition

| Workstream | Disposition |
|---|---|
| HARN-11 T06 negative-control classifier | OPEN — original narrow work order unchanged |
| HARN-09 static Compose contract | PASS according to existing workflow evidence |
| HARN-09 live exact-pinned-image proof | OPEN / BLOCKED — live matrix step skipped |
| Existing 18 module roots | Present; status varies by module as listed in §13.4 |
| Ten additional SSOT domains | No standalone module root found; discovery and implementation backlog opened |
| Marketplace Operating Mode | Architecture specified; implementation not evidenced in current tree |
| Production verification | OPEN; owner-controlled and credentialless from agent side |
| Repository code changes | NONE in this audit update |

**Closure rule:** this appendix is a repository-wide re-audit inventory and remediation register. It does not claim that all 28 modules are production-ready, nor that every source-level branch has been re-audited. Each module can move to a stronger status only after its detailed source/test evidence and applicable owner/production gates are attached.
