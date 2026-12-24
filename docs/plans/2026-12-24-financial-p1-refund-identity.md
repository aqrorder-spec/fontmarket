# Financial P1 Follow-up Batch B — P1-RF-02: refund operation identity + provider correlation (2026-12-24)

> Superpowers pipeline deliverable (REA → this plan → TDD → review → push-per-batch).
> Baseline: `main` @ `fe43821` (Batch A / P1-RF-01 CLOSED — main CI 51456904412 +
> matrix 51453330858 green).
> Source instruction: `FINANCIAL-P1-REFUND-FOLLOWUP.md` §3 (P1-RF-02), uploaded 2026-12-24.
> Execution order per the instruction §1: Batch B starts only from Batch A's closed
> baseline (met). One work item at a time; the Asset–S3 audit follows only after
> B's final Actions runs are green.

## 1. REA-verified defects (against fe43821)

1. **Provider idempotency key is amount-derived** — `PayPalPaymentGateway::refund()`
   builds `PayPal-Request-Id: 'refund-' . providerTxnId . '-' . amountMinor`.
   Two distinct refund operations on the SAME capture with the SAME amount share
   ONE provider idempotency key: the second operation replays the first movement
   (provider answers the original refund, `refundId` collides into our
   `(provider, provider_refund_id)` unique) or is silently deduplicated — either
   way distinct local operations are NOT distinct provider operations.
   `RefundGatewayRequest` carries no operation identity at all (providerTxnId /
   amountMinor / currency / reason only).
2. **Webhook convergence selects by amount** — `ProcessWebhook::applyRefundProcessed()`
   iterates `findOpenForTransaction()` and converges onto the FIRST open refund
   whose `amountMinor` equals the event amount. Two open same-amount refunds →
   the webhook can converge onto the WRONG local operation (the instruction's
   core P1: "amount is not an operation identity").
3. **One ambiguous `providerTxnId` field carries two meanings** — in
   `VerifiedPaymentEvent` the same field is the CAPTURE id for payment events and
   (in practice, via `findByProviderRefundId($event->providerTxnId)`) the REFUND
   movement id for refund events; the original capture identity is never carried.
4. **Refund webhooks can create rows with no correlation at all** — the current
   lane books a "separate movement" row whenever no same-amount open reservation
   exists; nothing ties that row to any operation identity, and the amount-only
   match is the only correlation mechanism.

## 2. Required identity model (instruction §3.3)

| Identifier | Owner | Existing/added | Notes |
|---|---|---|---|
| `refundRef` | marketplace | exists (`RF-`+22 base62, UNIQUE) | generated once at reservation, persisted — the operation identity |
| `providerRequestId` | provider idempotency | DERIVED: `'refund-' . refundRef` | no column; deterministic derivation documented + tested; same operation → same key on every retry; distinct operation → distinct key |
| `providerRefundId` | provider | exists (`refunds.provider_refund_id`, composite UNIQUE `(provider, provider_refund_id)`) | the refund MOVEMENT id |
| `providerCaptureId` | provider | exists implicitly (`payment_transactions.provider_txn_id`) | the ORIGINAL capture being refunded |
| `providerEventId` | provider | exists (UNIQUE webhook idempotency anchor) | webhook delivery identity |

## 3. Remediation design

### 3.1 Contract changes (frozen-seam VOs + interface)

- `RefundGatewayRequest` gains `refundRef` + `providerRequestId`
  (`toArray()` carries both; adapters + fakes + tests updated).
- `VerifiedPaymentEvent` gains refund-identity fields — `?string $providerRefundId`,
  `?string $providerCaptureId`, `?string $customId` (null for payment events;
  `providerTxnId` keeps its capture-id meaning for payment events, unchanged).
- `PaymentGatewayInterface` gains `refundResource(string $providerRefundId): ?RefundGatewayResource`
  — the provider-side refund-resource lookup (`GET /v2/payments/refunds/{id}` for
  PayPal), used when a refund webhook omits the custom reference (instruction
  §3.4 #4: resolve by refund id, never fall back to amount). New VO
  `RefundGatewayResource` (refundId, customId, captureId, amountMinor, currency).

### 3.2 PayPal adapter (operation-specific key + explicit webhook identity)

- `refund()` sends `PayPal-Request-Id: $request->providerRequestId` (operation
  identity, NOT `{captureId}+{amount}`) and carries the stable marketplace
  reference in the documented correlation field: request body
  `custom_id = $request->refundRef`; `note_to_payer` unchanged.
- `verifyWebhook()` for `PAYMENT.CAPTURE.REFUNDED`: resource `id` →
  `providerRefundId`; the original capture from the resource's `links[rel=up]`
  href (`/v2/payments/captures/{id}`) → `providerCaptureId`; resource
  `custom_id` → `customId` (empty → null; NO amount fallback);
  `orderReference` = custom_id (payment-event behavior unchanged).
- `refundResource()`: `GET /v2/payments/refunds/{id}`; 404 → null; parses
  custom_id + up-link capture id + amount/currency.

### 3.3 ProcessRefund (identity travels with the operation)

The reservation's persisted `refundRef` rides the gateway request:
`providerRequestId = RefundGatewayRequest::deriveProviderRequestId($refundRef)`
(pure, documented, tested). A retry of the SAME reservation re-derives the SAME
key (the key is a pure function of persisted state — replayable after arbitrary
time, which is also the ambiguous-timeout posture §3.4 #9: reservation stays
open; the operator retries the exact operation; after the provider's retention
window the `refundResource()` lookup + manual reconciliation take over).

### 3.4 ProcessWebhook refund lane — exact correlation ladder (replaces amount selection)

```
refund_processed event
  ├─ providerRefundId absent ────────────────► malformed: recorded only (no state change)
  ├─ customId absent ─────────────► (outside any DB txn) gateway->refundResource(providerRefundId)
  │      ├─ lookup fails transiently ────────► rethrow (5xx; provider redelivers; row undispositioned)
  │      └─ resource carries custom_id ──────► customId := resource.customId (+ capture id)
  └─ AtomicTransaction (F-04 lock discipline PRESERVED: payment-transaction row
        first, then webhook row):
        (0) resolve + lock the payment-transaction row (by refund row → txn, or
            by (provider, providerCaptureId));
        (a) webhook-row lock + processed_at re-check (PAY-006);
        (b) movement replay pre-check — findByProviderRefundId → recorded only;
        (c) EXACT correlation:
              customId → findByReference(refundRef) → open local operation;
              verify: provider matches, txn matches, amount+currency match,
              providerRefundId on the row is null-or-same;
              ANY mismatch/unknown/absent ─► UNMATCHED arm: no state change,
              webhook marked processed, audit 'payment.refund_unmatched'
              (visible reconciliation case) — the amount-only selection is
              GONE (findOpenForTransaction no longer called here);
        (d) converged row → processed + provider_refund_id + processed_at;
              order markRefundPartial/Full by event amount vs the transaction's
              paid total; outbox finance.refund_processed; audit row.
```

The webhook lane NEVER creates a refund row anymore (rows come only from the
reservation boundary or manual reconciliation); unknown/contradictory provider
correlation is visible and held — never guessed.

## 4. Regression plan (tests written FIRST, failing)

- **Unit/adapters**: derivation (distinct refundRef → distinct key; same → same);
  PayPal refund request contract (header = operation key, body carries custom_id,
  two same-amount ops → different keys); refund webhook identity parsing
  (refund id ≠ capture id, custom_id extracted, missing → null);
  `refundResource()` parsing + 404; fake-gateway dedup journal.
- **ProcessWebhook**: two open same-amount refunds — webhook for A converges
  onto A only (THE defect repro); unknown custom_id / missing custom_id with
  resource fallback / contradictory capture / duplicate movement / duplicate
  event ids / distinct events same movement → each deterministic + audible;
  movement replay keeps holding.
- **Mock HTTP lane** (PAY-005 pattern): fake PayPal server learns the refund
  endpoints; the real cURL transport proves the refund request/response
  contract + the same-key/same-movement replay at the protocol level. Real
  sandbox evidence stays owner-side (EXTERNAL-INTEGRATION-PLAN posture).
- **MySQL 8.4 concurrency**: R3′ webhook-before-response race (manual refund
  holds mid-provider-call; webhook converges onto the SAME reservation by
  refundRef; exactly one row/movement/event/reservation); R4′ two distinct
  same-amount operations (distinct keys, both settle; webhook for A closes A,
  B untouched); R1/R2 preserved verbatim (the cap invariants).

## 5. Release discipline (instruction §4)

Local gate green (SQLite full Tests + Security + architecture + contract
fixtures + `--check-only`) → push → monitor BOTH CI halves to completion;
record run ids/commit SHAs/test counts in docs/PROGRESS.md; ADR-0033 + index;
no SQLite-only closure. No schema change in this batch (the providerRequestId
derivation needs no column) → migrations:gate + contract unchanged (CI still
runs its full gate chain).

## 6. Acceptance criteria mapping (instruction §3.6)

Every checkbox in §3.6 is covered by a named test in §4; the PayPal sandbox
contract evidence items are executed at the MOCK HTTP-lane level here and
remain explicitly owner-side for live-sandbox confirmation (redacted artifacts
to be attached to docs/audit/EXTERNAL-INTEGRATION-PLAN.md when the owner runs
them — this plan does not claim them).
