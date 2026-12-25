# FIN-CP02/F02 Remediation — Finance Subscriber Failure Semantics (no silent swallow)

- **Batch:** FIN-CP02-F02-REM (finding F02, severity P2)
- **Date:** 2026-12-25 · **Baseline:** `main @ 34aec1b` (clean, pushed, CI `51793017464` GREEN; F01 CLOSED)
- **Source finding:** [docs/audit/FIN-CP02/REA-MAP.md](../audit/FIN-CP02/REA-MAP.md) §9 F02; [FIN-CP02-REPORT.md](../audit/FIN-CP02/FIN-CP02-REPORT.md) §4 disposition: *"Policy decision PD-01 (retry posture) + remediation when decided"* — the owner's `lanjut auto F02–F07` instruction (2026-12-25) authorizes the agent-side remediation; PD-01 is RESOLVED agent-side by this batch (see §6).
- **Discipline:** spec-first + TDD; audit-only lineage stays closed — this is a sanctioned source-change batch.

---

## 1. Problem (REA re-verified at `34aec1b`)

Both finance event-bridge subscribers in `modules/Finance/Config/Services.php` (the `order.paid` settlement handler and the `finance.refund_processed` refund-adjustment handler) wrap their command call in `try { ... } catch (Throwable) { log_message('error', ...) }` — the failure is swallowed after logging.

Dispatch-path reality (first-hand verified): `Common\Events\EventDispatcher::dispatch()` has EXACTLY ONE production caller — `Modules\Notification\Application\OutboxProcessor::process()` (the post-commit outbox drain; `rg '->dispatch\(' modules app` — no live in-process dispatch exists). The drain already implements per-row bounded retry:

```
subscriber throws → OutboxProcessor::handleFailure()
    attempts++ → 'pending' + next_attempt_at = now + 2^attempts  (backoff)
    attempts >= OUTBOX_MAX_ATTEMPTS (5) → 'failed' (terminal) + last_error (VARCHAR 500)
```

The finance `catch (Throwable)` DEFEATS this machinery: `dispatch()` returns normally, the row is marked `processed` even though the settlement/refund booking FAILED — delivery is at-least-once but finance EXECUTION is at-most-once with no automatic recovery, and the row's state LIES about finance execution (FIN-CP02 F02; FIN-INV-10 partial verdict). The comments' rationale ("never break the dispatching Payment/Order module") is moot for the only real dispatch path: the drain catches `Throwable` per row and never propagates subscriber failures to the business modules.

Idempotency preconditions for at-least-once execution are ALREADY PROVEN by the audit:
- settlement: one settlement per `(order_id, 'order_settlement')` + the `ledger_transactions.source_key` UNIQUE backstop (REC-08 committed no-op);
- refund adjustment: one adjustment per `(refund_ref, 'refund_adjustment')` + the same UNIQUE backstop (REC-07 committed no-op);
- co-subscribers on the same events (License issuance) are documented idempotent.

Replay-safety of a redelivered `order.paid` row therefore holds by construction — retrying a row can never double-book.

**Masking (why lanes stayed green):** no test exercises a FAILING finance command through the subscriber seam — the closures are private to `Config\Services::register()`, unreachable from tests; the swallow behavior itself was never asserted either. The new coverage (§3) closes both gaps.

## 2. Fix design

**(a) Testable subscriber classes** (the closures move out of `register()` into invokable classes with an injected lazy command factory — the lazy resolution-at-dispatch-time semantics are preserved verbatim):

- `Modules\Finance\Application\Events\SettlementSubscriber` — `__invoke(DomainEvent $event): void`; payload guard (`order_id > 0` else drop with the existing error log — malformed events are NOT retryable); then `($this->settlement)()->handle($orderId)` with **NO catch** — failures propagate to the drain.
- `Modules\Finance\Application\Events\RefundAdjustmentSubscriber` — same shape; guard `refund_ref !== '' && order_id > 0 && amount_minor > 0 && currency !== ''`; then `($this->refundAdjustment)()->handle($refundRef, $orderId, $amountMinor, $currency)` with **NO catch**.

The factory closure is duck-typed (`Closure(): object`) exactly like the current `self::recordOrderSettlement()` inside the closures — so tests can substitute failing doubles without `final`-class surgery.

**(b) Wiring** — `Config\Services::register()` subscribes the two instances:

```php
service('eventDispatcher')->subscribe('order.paid', new SettlementSubscriber(
    static fn (): object => self::recordOrderSettlement(),
));
service('eventDispatcher')->subscribe('finance.refund_processed', new RefundAdjustmentSubscriber(
    static fn (): object => self::recordRefundAdjustment(),
));
```

Docblock posture rewritten: failures PROPAGATE to the post-commit outbox drain, which retries with bounded exponential backoff (5 attempts, 2^attempts seconds) and finally marks the row `failed` (terminal) with `last_error` — visible, honest row state; `payment.refund_processed` co-subscriber isolation is unchanged (the drain's per-row catch is the isolation boundary).

**(c) Manual replay surface (the "with manual replay" claim made real)** — `spark finance:replay-settlement <orderId>` (`Modules\Finance\Presentation\Commands\ReplaySettlementCommand`, the GenerateStatementCommand idiom): re-runs `RecordOrderSettlement::handle($orderId)` for a terminal-`failed`/stale row's order; idempotent by construction (unknown order / non-paid / already-settled / held outcomes → `0`, printed as a no-op). This is a PROJECTION repair (no disposition authority involved — no F06 gate required; the use case is the audit's own replay contract). Refund-adjustment manual replay stays owner-side (rides Payment's recovery surfaces; F13's ProcessRefund posture) — recorded, not invented.

**No migration, no schema path, no guard/ledger math change.** PK/FK property audit (standing instruction): N/A — zero schema paths; migrations:gate manifest + Schema Contract Matrix unchanged.

## 3. TDD plan (red → green)

1. **T1 `SettlementSubscriberTest` (unit):** malformed payload (no `order_id`) → dropped, command NOT called, no exception; command throws `RuntimeException('ledger exploded')` → the SAME exception propagates (the F02 regression lock — this is the test that fails against the unpatched swallow); happy path → `handle($orderId)` called once with the parsed id.
2. **T2 `RefundAdjustmentSubscriberTest` (unit):** complete payload → `handle($refundRef, $orderId, $amountMinor, $currency)` with the parsed values; incomplete payload (each guard dimension) → dropped; command throws → propagates.
3. **T3 `OutboxRetryThroughFinanceSubscriberTest` (unit, the end-state proof):** the REAL `SettlementSubscriber` (throwing factory) subscribed on a REAL `EventDispatcher` + the REAL `OutboxProcessor` over `InMemoryOutboxEventRepository` + `FixedClock` (the OutboxProcessorTest idioms): an `order.paid` row whose settlement fails → row NOT `processed`, `pending` with `attempts=1`, `next_attempt_at = now+2s`, `last_error` carries the failure message, `process()` returns 0; after the backoff elapses (factory now succeeds) the row drains to `processed`. Pre-fix red state: the swallow would mark the row `processed` on the FIRST pass.
4. **T4 (kept):** the existing drain-machinery tests (`OutboxProcessorTest` backoff/terminal/lease lanes) remain the retry-semantics evidence; the replay command's idempotency evidence is `RecordOrderSettlementTest`'s replay no-op lanes + REC-08.

**Red proof:** T1/T2 (propagation cases) and T3 fail against the current closures (swallow) — red-first by design; CI executes (no local PHP runtime in this sandbox, §6).

## 4. Acceptance criteria

1. T1–T3 green in CI; full suite otherwise unchanged (no existing test asserts the swallow — verified by `rg 'settlement failed' tests/`).
2. CI green on the pushed batch (MySQL 8.4; migrations:gate inventory/pre/post PASS unchanged; composer audit + vite unchanged).
3. Zero behavior change beyond the failure path: successful settlement/refund dispatch identical; malformed-payload drop semantics identical.
4. Ledger rows recorded (SDD_LEDGER / PROGRESS / MEMORY); F02 marked CLOSED in the audit trail with the PD-01 resolution note.

## 5. Out of scope (owner-side, never implied)

F03/F04/F05/F06/F07 (own batches); F14 + PD-02/PD-03/PD-04 policy decisions; refund-adjustment manual replay CLI (rides Payment recovery surfaces per F13); License-subscriber swallow (not a FIN-CP02 finding — module-consistent posture, unchanged); PRODUCTION_GAPS_DEFERRED list.

## 6. Evidence plan + honesty notes

Local php lane unavailable in this sandbox (no PHP runtime — the F01 batch precedent): the red state is argued in §3, CI is the batch's sole executor. Push at batch completion (standing instruction), monitor CI to GREEN, record run ids in the ledger rows. **PD-01 resolution (agent-side, this batch):** finance event execution now auto-retries with bounded attempts (5) + exponential backoff via the SAME machinery every other subscriber uses; terminal failures are visible (`failed` + `last_error`) and manually replayable (`finance:replay-settlement`). The thresholds (5 / base 2) stay `NotificationRules` constants — owner may re-tune without code change.
