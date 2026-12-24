# P1-RF-02 Follow-up — Refund Retry & Recovery Implementation Plan

**Date:** 2026-12-24
**Baseline:** `main` @ `0868b1d` (Batch B CLOSED — refund operation identity + provider correlation, ADR-0033)
**Instruction:** upload/P1-RF-02-RETRY-REFUND-RECOVERY.md (the follow-up handoff)
**Related:** ADR-0032 (cumulative allocation), ADR-0033 (operation identity), this batch closes the remaining lifecycle gap: retry + recovery.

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
