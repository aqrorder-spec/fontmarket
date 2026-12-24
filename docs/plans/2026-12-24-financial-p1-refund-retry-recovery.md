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

# Financial re-audit follow-up — P1-FIN-RR-05 / RR-06 (Batches J–K)

**Date:** 2026-12-24 · **Baseline:** `main @ 93e14f1` (the RR-01…04
closed tree) · **Instruction:** upload/financial-follow-up-rr05-rr06.md
· **ADR:** ADR-0035 (amendment section A/B) · **Priority:** P1 — release
gate before Asset–S3 Distributed Consistency.

## Batch ledger

| Batch | Finding | Commit | First CI run | Resolved evidence |
|---|---|---|---|---|
| J | RR-05 strict lease fencing (NULL stored token) | `1b6cd47` | (with K) `51609813689` FAILED — the R13 write-once anchor assertion compared against a RECOMPUTED wall clock (6s drift while the child processes ran) | fix `8565b80` |
| K | RR-06 resolved-case verdict consistency + P2-RR-10 resolve() removal | `31a50b6` | (same run; matrix `51609813618` SUCCESS — the repositories-path change triggered it) | fix `8565b80` |
| CI-feedback r2 | R13 worker-C scripted-resource identity (amount 0 → the finalizer's exact-identity check correctly refused; the harness was wrong, not the product) | `8565b80` | `51610820446` FAILED — worker C answered manual-review instead of recovered | fix `df3b12e` |
| CI-feedback r3 | worker C scripts the operation's OWN amount/currency/capture/movement identity (the R9 pattern) | `df3b12e` | **CI `51613050008` SUCCESS** | CLOSED |

### Final green run contents (`df3b12e`, run `51613050008`)

| Check | Result |
|---|---|
| migrations:gate inventory / pre / post | PASSED |
| Unit tests (Tests) | 1603 tests, 7413 assertions (26 MySQL-env-gated skips) |
| Security | 255 tests, 823 assertions — OK |
| **MySQL concurrency (mysql:8.4 service)** | **26 tests, 1425 assertions — OK, ZERO skips (R1–R13 executed, including R13 + the RR-06 R12 extension)** |
| Schema Contract Matrix | `51609813618` SUCCESS on `31a50b6` (MySQL 8.4 + MariaDB 11.4 + parity — triggered by the repositories-path change; no migration/schema files changed in this remediation, so no further matrix run applies) |
| Composer audit | no advisories |
| Vite build | built ok |
| GitHub Actions | SUCCESS |

## Root causes fixed

- **RR-05:** the finalizer's ownership test required the STORED token to
  be non-null before comparing, so an old non-null token passed when the
  row's lease had been legitimately released (`retry_lease_token IS
  NULL`). Now: strict equality including NULL semantics; the exception
  factory represents the nullable stored token honestly; the stale
  catch answers the ownerless posture with the refused
  stale-claim-ownership-lost result (never a fabricated live owner).
- **RR-06:** the manual resolution terminal branch bypassed
  `resolveIfOpen()` for already-resolved cases (no verdict comparison),
  and the finalizer healed legacy OPEN cases but never rejected a
  RESOLVED case contradicting the terminal refund. Now: the shared
  `RefundRecoveryVerdict` rule (processed→processed, rejected→rejected)
  guards the finalizer's terminal no-op, the terminal transition
  (resolveOpenCaseFor), and the manual terminal branch; a mismatch is
  the typed `recovery-case-verdict-conflict` — stamps never overwritten.
- **P2-RR-10:** the unconditional `resolve()` repository write was
  removed everywhere (interface, database repository, in-memory double);
  the one legacy call site migrated to the CAS; a contract-guard test
  keeps it gone.

## Test coverage added

- Unit: 7 new tests — the RR-05 stale-token-against-NULL regression
  (fails on the audited buggy condition; zero side effects asserted),
  RR-06 lifecycle Cases A/B (manual conflict both directions, stamps
  stand), C/D (finalizer detects either mismatch), E (matching pair
  idempotent on both paths), and the P2-RR-10 contract guard.
- Integration (real SQLite schema): 2 new tests — the inconsistent
  pair refuses BOTH the manual and finalizer paths with no stamp/audit/
  event movement; the matching pair replays idempotently.
- MySQL 8.4 concurrency lane: R13 (the stored-token-NULL race — 12-step
  scenario with the canonical fresh-claim convergence) + the R12
  extension (a previously-resolved contradictory row is never
  misreported as a successful replay: both decision directions conflict,
  no stamp moves) — executed on the CI mysql:8.4 service, zero skips.

## P2 register (explicitly tracked, not silently closed)

RR-07 / RR-08 / RR-09 remain OPEN — deferred with the owner's release
targets as GitHub issues **#2 / #3 / #4** (problem statement, required
behavior, required tests each). None blocks the RR-05/RR-06 P1 gate.

## Final state

Batches J → K completed in order; local gates green before the push
(full Tests 1884/8236; Security 255/823; payment unit 258/1085; payment
integration 39/269; vite build; composer audit clean). Final CI GREEN on
`df3b12e` (`51613050008`) and the matrix on the repositories change
(`51609813618`). **FINANCIAL CLOSED for RR-05 and RR-06; the Asset–S3
Distributed Consistency audit may begin from this baseline.**
