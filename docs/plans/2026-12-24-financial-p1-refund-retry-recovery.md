# P1-RF-02 Follow-up — Refund Retry & Recovery Implementation Plan

**Date:** 2026-12-24
**Baseline:** `main` @ `0868b1d` (Batch B CLOSED — refund operation identity + provider correlation, ADR-0033)
**Instruction:** upload/P1-RF-02-RETRY-REFUND-RECOVERY.md (the follow-up handoff)
**Related:** ADR-0032 (cumulative allocation), ADR-0033 (operation identity), this batch closes the remaining lifecycle gap: retry + recovery.
**Financial P1 remediation (P1-FIN-RR-01…04):** the follow-up's hardening is
recorded in ADR-0035 with its own batch ledger (Batches F–I) appended below.

## Goal

1. Retry the SAME existing refund operation (persisted reservation, exact capture, amount, currency, `custom_id`, deterministic `PayPal-Request-Id`) — never a new `refundRef`.
2. Recover safely after provider idempotency retention expires: known movement ID → GET + exact verification; unknown movement + expired window → a visible manual-reconciliation case, never a blind POST.
3. Hardening: one canonical finalization path; atomic unmatched-webhook disposition; currency/resource fail-closed guards; F-04 lock discipline everywhere; no DB transaction across provider I/O.

## Verified provider facts (checked 2026-12-24, docs fetched live)

- `PayPal-Request-Id` idempotency: "You can retry calls for as long as the server stores the ID... The user can make the call again with the same ID in the `PayPal-Request-Id` header for up to 45 days" — developer.paypal.com/api/rest/requests/ (refund-captured-payment example).
- Refund POST response resource: `id`, `status`, `amount{currency_code,value}`, `custom_id`, `links[rel=up]` → the parent capture — developer.paypal.com/api/payments/v2/captures-refund.
- Refund resource `status` enum: `CANCELLED | FAILED | PENDING | COMPLETED` — developer.paypal.com/api/payments/v2/definitions/refund_status.
- No documented "search refunds by capture" endpoint exists → after the window expires with an unknown movement ID there is NO safe provider lookup; that path becomes manual review (exactly the §3.2 table).

## Architecture decisions

- **Retention policy seam** (spec §3.3): `RefundRetryPolicy` domain value — per-provider safe replay window. PayPal: documented retention 45 days minus a conservative 5-day margin → replay allowed only within **40 days** of `first_provider_request_at`. Providers without a documented policy (the fake adapter) answer "automatic replay not guaranteed" (null) → retry refuses to POST after an ambiguous outcome.
- **Persistence** (WP-7): retry/lease metadata lives ON the `refunds` row (`first_provider_request_at` written at reservation insert — committed before the first outbound call by construction; `retry_attempts`, `last_attempt_at`, `retry_lease_expires_at`, `retry_lease_token`), because it is 1:1 operational state of the operation and the F-04 boundary already locks/reads that row. Manual-reconciliation lives in a NEW `refund_recovery_cases` table (one per operation, UNIQUE `refund_id`) — durable, operator-visible, resolvable only by an explicitly authorized use case that captures actor + evidence.
- **Legacy open rows** (no `first_provider_request_at`): backfilled from `created_at` (the earliest possible request timestamp) — never "now" — so no legacy window is ever renewed.
- **Fencing**: lease token is an opaque claim id stored on the row; the finalizer re-reads the canonical row under the F-04 lock and refuses a stale claimant (typed) whenever the row is still open and the stored token differs. A terminal row answers the committed no-op first (idempotence beats fencing). Lease survives process death; expiry (15 min) allows reclaim with a fresh token.
- **Finalizer** (WP-4): `FinalizeRefundOperation` — one canonical transition service taking the payment-transaction lock FIRST, then (when present) the webhook-row lock + disposition stamp, then the refund row lock; verifies exact refundRef/movement/capture/amount/currency agreement; enforces `requested|approved → processed|rejected`; no-ops a terminal row; writes order mutation + outbox event + audit + lease clear in the same boundary. `ProcessRefund::settle`, `ProcessWebhook::applyRefundProcessed` convergence, retry, and recovery all delegate to it.
- **Unresolved provider status** (WP-2): PayPal refund statuses map deliberately — `COMPLETED`→processed, `PENDING`→approved, `CANCELLED|FAILED`→rejected; anything else is **unresolved**: the reservation stays open (movement id recorded when known), never a rejection guess.
- **Webhook no-anchor unmatched arm** (WP-5): its own small `AtomicTransaction` (webhook-row lock → `processed_at` re-check → disposition + audit commit together), so an audit failure rolls the disposition back and provider redelivery can resume.

## Batches (mirroring the handoff §8)

| Batch | Deliverable | Gate |
|---|---|---|
| A | `RefundGatewayResource` status; unresolved posture; `RefundRetryPolicy`; migration (retry metadata + `refund_recovery_cases` + legacy backfill); repository contracts; schema-contract + inventory + migration tests | unit + migration gates + schema contract |
| B | `FinalizeRefundOperation`; `ProcessRefund` refactor (first-request-at at insert; unresolved handling); `RetryRefundOperation` lease/fencing; wiring | ProcessRefund/Retry unit + SQLite integration |
| C | `ReconcileRefundOperation` (known-ID GET recovery; expired+unknown → manual case); manual resolution use case; recovery repository/query; PayPal adapter + fake-server status protocol tests | PayPal adapter + cURL fake-server + integration tests |
| D | Atomic unmatched webhook arm (no-anchor); resource-fallback consistency; Finance `RecordRefundAdjustment` currency guards | ProcessWebhook/Finance tests |
| E | MySQL concurrency R5–R10; CLI `payment:retry-refund` / `payment:reconcile-refunds` / `payment:resolve-refund`; ADR-0034 + ledger docs | full required CI + MySQL 8.4 matrix; MariaDB matrix (schema changed) |

## Non-goals (handoff §1 honored)

- No P1-RF-01 redesign (ADR-0032 stays closed; only regression coverage that retry/recovery emits ≤1 `finance.refund_processed` per `refundRef`).
- No accounting-formula or DEC-010 changes; no new-refund-row recovery; no amount/list/first-open matching; no Asset–S3 work; no live-sandbox claims (mock evidence stays labeled MOCK).

---

# Financial P1 remediation — P1-FIN-RR-01…04 (Batches F–I)

**Date:** 2026-12-24 · **Baseline:** `main @ bc9afad` (the final financial
re-audit) · **Instruction:** upload/P1-FIN-RR (financial P1 remediation —
refund retry & recovery hardening) · **ADR:** ADR-0035

## Batch ledger

| Batch | Finding | Commit | First CI run | Resolved evidence |
|---|---|---|---|---|
| F | RR-01 lease fencing | `d476374` | `51591071729` FAILED — R11's audit assertions queried a nonexistent `entity_id` column (audit_logs keys are `target_type`/`target_id`) | fix `35a67c8` |
| G | RR-02 durable recovery case | `d3714ed` | `51592254151` FAILED — same `entity_id` column | fix `35a67c8` |
| H | RR-03 case lifecycle | `5bc1633` | `51595115544` FAILED (same column) + Schema Contract Matrix `51595115482` SUCCESS | fix `35a67c8` |
| I | RR-04 provider identity | `2c0a02e` | `51596160769` FAILED (same column) | fix `35a67c8` |
| CI-feedback r1 | audit column fix | `35a67c8` | `51596374251` FAILED — R12 exposed TWO real defects: (1) the operator actor ids had no `users` rows, so the `resolved_by` FK killed the resolution UPDATE; (2) `resolveIfOpen` misread the FAILED update (zero affected rows, case still open) as a 'conflict' verdict | fix `73d1d7a` |
| CI-feedback r2 | resolveIfOpen still-open guard (a failed update is never a verdict) + R12 real operator users | `73d1d7a` | **CI `51598123423` SUCCESS** + **Schema Contract Matrix `51598123346` SUCCESS** | CLOSED |

Post-implementation housekeeping on the green tree: `d3e5e39` (dropped a
stray SQLite journal artifact) → `51598161033` SUCCESS; `f88ad08`
(gitignored the tests lane's SQLite side-files) → `51598188583` SUCCESS —
the final full-CI evidence from the final branch.

### Final green run contents (`73d1d7a`, run `51598123423`)

| Check | Result |
|---|---|
| migrations:gate inventory / pre / post | PASSED |
| Unit tests (Tests) | 1593 tests, 7346 assertions (25 MySQL-env-gated skips) |
| Security | 255 tests, 823 assertions — OK |
| **MySQL concurrency (mysql:8.4 service)** | **25 tests, 1240 assertions — OK, ZERO skips (R11 + R12 executed)** |
| Composer audit | exit 0 |
| Vite build | built ok |
| GitHub Actions | SUCCESS |

## Root causes fixed (per finding)

- **RR-01:** `releaseLease()` cleared the lease by bare row id from the
  worker's pre-call snapshot (no token CAS), and `anchorUnresolved()` had no
  fencing at all — a stale worker could delete the newer worker's lease and
  stomp its attempt metadata, and a conflicting movement could arrive
  silently.
- **RR-02:** `openManualReviewCase()` caught `Throwable` and assumed the
  unique anchor held an existing case — connection/commit/FK failures were
  reported as manual-review success with an audit row claiming it.
- **RR-03:** nothing closed the recovery case when the refund reached
  terminal (open case over terminal refund), and manual resolution trusted
  a pre-transaction case read with an unconditional resolve — a late
  operator could overwrite the committed decision.
- **RR-04:** `refundResource()` echoed the REQUEST path id into the DTO
  (identity checks tautological), and the recovery lane never verified the
  resource's `custom_id` against the local `refundRef` — amount/capture
  agreement could finalize a foreign resource.

## Test coverage added

- Unit: 24 new tests across RR-01 (5), RR-02 (6), RR-03 (13), RR-04 (8) —
  lease CAS/fencing, persistence failure classes (insert/commit/FK/
  mismatch/resolved duplicate), lifecycle convergence + terminal policy +
  idempotence, adapter response-identity + recovery identity refusals.
- Integration (real SQLite schema): 4 new tests — atomic case+audit
  rollback, verified duplicate on the real UNIQUE anchor, conflicting row
  refused, retry finalization closes the case in the same commit.
- MySQL 8.4 concurrency lane: R11 (stale worker fencing, 12-step scenario)
  + R12 (two operators, conflicting decisions, first-committed wins, late
  replay idempotent) — executed on the CI `mysql:8.4` service, zero
  required-case skips.

## Final state

Batches F → G → H → I completed in order; local gates green before every
push (Tests 1593/7346 + Security 255/823 at `2c0a02e`); CI evidence and the
finding resolution matrix recorded in the final report and ADR-0035.
