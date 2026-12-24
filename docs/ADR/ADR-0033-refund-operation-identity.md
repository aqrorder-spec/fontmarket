# ADR-0033 — P1-RF-02: refund operation identity + provider correlation

- **Status:** ACCEPTED (2026-12-24, financial P1 follow-up Batch B — plan
  `docs/plans/2026-12-24-financial-p1-refund-identity.md`; instruction
  `FINANCIAL-P1-REFUND-FOLLOWUP.md` §3, baseline `main @ fe43821`)
- **Context:** the P1 re-audit found the refund pipeline treated the AMOUNT as the
  operation identity, four ways. (1) `PayPalPaymentGateway::refund()` built
  `PayPal-Request-Id` from `{captureId}-{amount}`: two DISTINCT same-amount
  operations on one capture shared ONE provider idempotency key — the second
  operation replayed the first movement (movement-id collision into the
  `(provider, provider_refund_id)` unique) or was silently deduplicated.
  (2) `ProcessWebhook::applyRefundProcessed()` selected the open refund to
  converge by iterating `findOpenForTransaction()` and matching `amountMinor` —
  two open same-amount refunds could converge onto the WRONG local operation.
  (3) `VerifiedPaymentEvent::providerTxnId` carried two meanings (capture id for
  payment events, refund movement id in practice for refund events — the original
  capture identity never rode refund events). (4) The refund webhook lane could
  create rows with NO correlation anchor at all (amount-only match).

## Decisions

1. **The operation identity model (instruction §3.3).** Five identifiers, never
   collapsed: `refundRef` (marketplace, persisted at reservation, `RF-`+22
   base62, UNIQUE — THE operation identity), `providerRequestId` (provider
   idempotency key, DERIVED), `providerRefundId` (the provider MOVEMENT id,
   composite-unique with provider), `providerCaptureId` (the ORIGINAL capture
   being refunded), `providerEventId` (webhook delivery identity).

2. **The provider key is a pure derivation, not state.**
   `RefundGatewayRequest::deriveProviderRequestId(refundRef) = 'refund-' . refundRef`
   — a pure function of the PERSISTED reservation reference: any retry of the
   same reservation re-derives the same key after arbitrary time (also the
   ambiguous-timeout posture §3.4 #9 — reservation stays open, the operator
   retries the exact operation, and after the provider's retention window the
   `refundResource()` lookup + manual reconciliation take over), while two
   distinct operations can never share a key by construction. No column, no
   randomness, no amount involvement.

3. **The PayPal contract carries identity explicitly.** `refund()` sends
   `PayPal-Request-Id` = the operation key and the body's documented correlation
   field `custom_id = refundRef`. `verifyWebhook()` for
   `PAYMENT.CAPTURE.REFUNDED` splits the resource into `providerRefundId`
   (resource `id`), `providerCaptureId` (the `links[rel=up]` capture href), and
   `customId` (resource `custom_id`; missing stays NULL — NO amount fallback).
   New interface method `refundResource(providerRefundId)` =
   `GET /v2/payments/refunds/{id}` (404 → null; anything non-OK fails closed)
   returning the new `RefundGatewayResource` VO.

4. **The exact correlation ladder replaces amount selection (ProcessWebhook).**
   Missing `custom_id` resolves through `refundResource()` OUTSIDE any DB
   transaction (transient lookup failure rethrows — the provider redelivers);
   inside the F-04-lock-discipline AtomicTransaction the ladder is: webhook-row
   idempotency → movement replay pre-check (`findByProviderRefundId`) →
   `customId` → `findByReference(refundRef)` with full verification (provider
   matches, txn matches, amount+currency match, `provider_refund_id` on the row
   null-or-same). ANY mismatch/unknown/absent lands in the UNMATCHED arm: no
   state change, webhook marked processed, `payment.refund_unmatched` audit —
   visible and held, never guessed.

5. **The webhook lane never creates refund rows.** Rows come only from the
   reservation boundary (ProcessRefund) or manual reconciliation; unknown or
   contradictory provider correlation is surfaced, not booked against a guess.

6. **Evidence lanes (tests written first).** Unit/adapter: derivation (same
   refundRef → same key; distinct → distinct), refund request contract (header
   key + custom_id body; two same-amount ops → different keys), refund webhook
   identity parsing (refund id ≠ capture id; custom_id extracted; missing →
   null), `refundResource()` parsing + 404, fake-gateway dedup journal.
   ProcessWebhook: THE defect repro (two open same-amount refunds — the
   webhook for A converges onto A only), unknown custom_id, resource
   fallback, contradictory capture, duplicate movements/events, replay holds.
   Mock HTTP lane (PAY-005 pattern): the fake PayPal server derives movement
   ids from the operation key (same key → same movement replay, distinct keys
   → distinct movements) and the REAL cURL transport proves the refund
   request/response contract + resource lookup at the protocol level; live
   sandbox evidence stays owner-side (EXTERNAL-INTEGRATION-PLAN posture).
   MySQL 8.4 concurrency: R3′ webhook-before-response (converges by refundRef
   identity, exactly one row/movement/event), R4′ two distinct same-amount
   operations stay distinct under the webhook race (sibling expectations
   derive from child outputs, never row order — CI-feedback lesson).

## Consequences

- Distinct refund operations are now distinct provider operations at every
  layer (key, movement, webhook convergence) — the amount-selection defect
  class is structurally unreachable: `findOpenForTransaction` is no longer
  called in the webhook lane at all.
- Genuinely foreign refund events (not ours: no custom_id, unknown movement)
  are VISIBLE (`payment.refund_unmatched`) instead of silently booked — the
  operator's reconciliation surface shrinks to real anomalies.
- No schema change: the derivation needs no column, `migrations:gate` +
  contract manifest unchanged; the composite uniques already in place enforce
  the movement replay.
- Cost: a refund event whose provider movement is unknown requires a manual
  reconciliation step (by design — fail-visible over fail-guessed); the
  ambiguous-timeout posture defers to provider retention windows instead of
  inventing local state.
- ADR-0032's allocation anchor (Batch A) consumes the SAME refundRef as its
  ledger source-key root — one operation identity across payment and finance.
