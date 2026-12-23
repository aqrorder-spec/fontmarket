# Financial P0 Remediation — Payment/Order/Checkout/Finance invariants (2026-12-24)

> Superpowers pipeline deliverable (REA → this plan → TDD batches → review → push-per-batch).
> Audit baseline: `ad90b21bc412961c00d2a1d65b8e14e1b71a345a` (the wave-4 docs close-out commit).
> Scope: the five confirmed P0 financial findings (F-01..F-05) from
> `FINANCIAL-P0-REMEDIATION-INSTRUCTIONS.md` (upload; audit prompt of 2026-12-24).
> Each finding is REA-verified against the baseline before its batch is implemented.

## Execution model (unchanged from waves 3/4)

- Local lane: static PHP 8.4.13 (`/home/z/php/bulk/php`) — full `Tests` + `Security` suites on
  SQLite, schema-contract fixtures + `--check-only`. MysqlConcurrency runs in CI (MySQL 8.4);
  the MariaDB side is covered by the schema-contract-matrix workflow.
- Push policy (client rule #5): push to `main` with PAT when a BATCH completes and the local
  suite is green; monitor the Actions run to completion before the next batch.
- Each batch = logical commits + docs ledger updates (SDD_LEDGER/PROGRESS/MEMORY/TRACEABILITY).
- Working rules from the instructions (§2.2) apply verbatim: AtomicTransaction everywhere, locks
  re-read inside the enforcing transaction, provider I/O outside transactions, integer minor
  units + explicit currency, stable business-source anchors, outbox/audit atomic, race tests.

## Batch 1 — F-01: initiation must not report success before a confirmed local commit

REA finding (against `ad90b21`): `InitiatePayment::initiate()` calls the provider, then opens a
RAW `db()->transBegin()` for attempt+outbox+audit and calls `transCommit()` WITHOUT checking
begin/commit results — a failed begin/commit still falls through to `return new
PaymentInstruction(...)` (lines 154–193). The provider payment exists while the local anchor may
not: a later `payment_succeeded` webhook hits `latestForOrder() === null` and is consumed as a
processed NO-OP (`ProcessWebhook::applyPaymentSucceeded`, line 293) — the provider payment is
orphaned irreversibly. Additionally `FakePaymentGateway::createPayment()` mints a NEW session
per call (no idempotency-key dedup), so a retry of the same key creates a second provider payment
in the default posture (PayPal dedups by PayPal-Request-Id; the fake must mirror it).

Remediation design — **two-phase initiation with a durable pre-call intent row**:

1. **Phase A (AtomicTransaction #1):** insert the attempt row BEFORE the provider call —
   status `initiated` (no new enum state; the machine is untouched), `provider_reference` NULL,
   `redirect_url` NULL, real `idempotency_key` + `expires_at`. This row is the durable anchor
   that (a) a webhook arriving during/after an ambiguous initiation resolves against
   (`latestForOrder` finds it), and (b) recovery re-reads by key.
   Audit action: `payment.initiation_opened`.
2. **Provider call** outside any transaction (unchanged posture).
3. **Phase B (AtomicTransaction #2):** `lockForUpdate` re-read + conditional
   `recordSession(attemptId, providerReference, redirectUrl, expiresAt)` —
   `UPDATE ... WHERE id=? AND provider_reference IS NULL`; `affectedRows === 1` means THIS
   caller recorded the session → append the `PaymentInitiated` outbox event + audit
   `payment.initiated` inside the same transaction. Losers re-read the winner's row.
4. **Provider failure:** the phase-A row stays `initiated` + null reference (durable, visible
   in ops/reconciler); audit `payment.initiation_failed`; throw `GatewayUnavailable` — never a
   normal instruction.
5. **Transaction failures:** every phase wrapped in `Common\Tx\AtomicTransaction` —
   `notOpened`/`silentFailure`/`commitRefused`/`commitAmbiguous` all surface typed; no code
   path returns an instruction after an unconfirmed commit.
6. **Ambiguity recovery:** on a phase-B `TransactionFailure`, re-read by idempotency key:
   reference landed → return the instruction (RECOVERED — commit landed); else re-run phase B
   once; a second failure throws the new typed
   `PaymentInitiationAmbiguous` (order id, idempotency key, provider reference) — the visible
   operational exception the instructions demand.
7. **Replay:** same key → the same attempt row; a phase-A-only row (null reference, e.g.
   after a provider failure) is RE-OPENED through the same provider call (adapter dedups by
   idempotency key) + phase B — one attempt row + one provider payment per key, ever.
8. **`FakePaymentGateway::createPayment` dedups by idempotency key** (mirrors PayPal's
   PayPal-Request-Id): repeated key → the SAME session reference + result.

| # | Task | Files | Test |
|---|------|-------|------|
| 1a | Interface: `recordSession(int $attemptId, string $providerReference, string $redirectUrl, string $expiresAt): bool` (conditional single-writer write; returns whether THIS call wrote) on the attempt repository contract. | `PaymentAttemptRepositoryInterface.php` | interface + impl lanes |
| 1b | Implementations: Database (conditional UPDATE + affectedRows) + InMemory test fake. | `DatabasePaymentAttemptRepository.php`, `tests/_support/Payment/InMemoryPaymentAttemptRepository.php` | unit |
| 1c | Command rewrite: two-phase flow per design above. | `InitiatePayment.php` | lanes below |
| 1d | Typed exception `PaymentInitiationAmbiguous` with order/key/reference context. | `Domain/Exceptions/` | lane |
| 1e | Fake adapter idempotency-key dedup on createPayment. | `FakePaymentGateway.php` | unit |
| 1f | Webhook lane: `applyPaymentSucceeded` settles against the intent row (unchanged code — proven by a new lane where the attempt carries NULL provider_reference). | `ProcessWebhookTest.php` (new lane only) | unit |

F-01 required lanes (per instructions §F-01): success persists attempt+outbox+audit; provider
failure → no instruction; write-failure-before-commit rolls back attempt+outbox+audit as one
unit (SQLite integration lane with the REAL Database repository — the in-memory fake cannot
prove rollback); commit ambiguity → no normal success + recovery without duplicates
(StubConnection-injected command, scriptable transCommit throw — the AtomicTransactionTest
pattern); retry same key → one logical attempt + one provider payment; webhook during the
initiation window is not consumed as a no-op.

## Batch 2 — F-02: order expiry + capture/settlement coordination

REA notes (from the instructions + source walk during batch 2): `ExpireOrdersCommand` flips
`pending_payment` orders to `expired` without touching the payment attempt (may stay
`initiated`/`redirected`); `CapturePendingPayment`/`ReconcilePayments`/`SettlePaymentSucceeded`
decide on payment-attempt state without consistently validating the canonical order state, so
a captured payment can commit "payment success" while the order transition is skipped —
captured funds detached from fulfillment/finance (`order.paid` never fires).

Design (per instructions): canonical eligibility in the capture decision; one documented lock
order (order row BEFORE attempt row — both expiry and capture lock in that order and re-read
inside the enforcing transaction); a durable late-payment recovery state when the provider
captures after expiry (idempotent by provider reference + order/attempt identity); the
reconciler excludes expired orders from normal capture and processes late-payment recovery
separately. Detailed REA + file plan lands in this batch's commit message.

## Batch 3 — F-03: coupon funding + settlement allocation

REA notes (from the instructions): `ConfirmCheckout` writes item discount 0 + item totals from
undiscounted unit price; `RecordOrderSettlement` aggregates item totals without the order-level
discount — allocation basis 4,500 while 4,050 captured; no funding source exists. Design:
explicit funding-policy configuration boundary (seller-funded vs marketplace-funded — the PRD's
coupon is a marketplace promotion, verified during REA), immutable order/coupon discount
snapshot, deterministic integer minor-unit allocation with a documented remainder rule,
balanced ledger legs including the subsidy leg, refund reversals on the same snapshot.

## Batch 4 — F-04: refund cumulative cap serialization

REA notes: `ProcessRefund` reads cumulative refunded BEFORE its transaction; webhook refund
lanes lock the webhook event row, not a shared refund-cap anchor — two different refund IDs can
both pass the remaining-balance check. Design: the original payment transaction row as the
common lock anchor (FOR UPDATE) for ALL refund entry points; reservation persisted under the
same transaction before the provider call; ambiguous provider outcomes keep the reservation;
unique (provider, provider_refund_id) preserved + local refund-operation identity; MySQL
concurrency lanes for the two-race outcomes.

## Batch 5 — F-05: payout reservation per (creator, currency)

REA notes: `PayableQuery` ignores in-flight requests; `RequestPayout` inserts without a shared
lock — two requests reserve the same payable. Design: a canonical `payout_balance` anchor row
per (creator_id, currency) (UNIQUE, safe create-before-lock), `available = ledger_payable −
active_reservations` computed INSIDE the `AtomicTransaction` after lock+re-read; reservation
lifecycle explicit (requested/approved/processing reserved; rejected/cancelled release once;
failed per retry policy; completed converts without double deduction); `ProcessPayout` locks
in the same documented order; `PayableQuery` exposes payable/reserved/available separately;
MySQL concurrency lanes for the concurrent-request race.

## Release gate (instructions §9)

Tracked in the remediation ledger row for this wave: all five invariant checklists, MySQL 8.4 +
MariaDB 11.4 matrix runs, schema-contract + CI green, migration/rollback notes, observability
lanes (§7), and the before/after invariant summary.
