# Wave 3 Plan — Reusable Atomic & Transaction Foundation (audit a9d1743, §Batch 3+) — 2026-12-23

> Superpowers pipeline deliverable (REA re-verification of every Wave-3 finding against source
> at `23de1e6` precedes this plan; execution = TDD batches → local gate → push per batch).
> Input: `prompt_audit_repositori_production_readiness.md` §Wave 3 + `docs/plans/2026-12-23-production-readiness-remediation.md` §Batch 3+.
> Baseline: `main @ 23de1e6` (waves 1+2 CI-green: runs 51366126838 + 51366126789; local suite 1322/5318 + Security 234/715 + fixtures PASS).

## REA verification notes (re-confirmed against source at 23de1e6)

* **TXN-001** — `ConfirmCheckout` (step 10), `PlaceOrder` (step 4), `MutateOrderStatus::transact`,
  `ProcessRefund` (both movements) all call `transBegin()/transCommit()` with unchecked return
  values and no `transStatus()` pre-check; `SettlePaymentSucceeded` (session-19) is the only
  three-valued-commit implementation. Confirmed.
* **PAY-001** — `ConfirmCheckout.php:289` passes `OpaqueId::generate()->value` as the payment
  idempotency key; a retry after a step-10 persistence failure re-runs the (idempotent) order
  placement then opens a SECOND provider session for the same order. Confirmed.
* **PAY-002** — `ProcessRefund.php:118` bounds only against `paidTotalMinor`; the webhook refund
  lane (`ProcessWebhook::applyRefundProcessed`, amount check at :241-243) likewise; no
  cumulative refunds SUM; `refunds.provider_refund_id` carries no UNIQUE. Confirmed.
* **PAY-003** — `applyPaymentFailed` (:359-477) reads the attempt unlocked (`latestForOrder`),
  writes without `lockForUpdate`, unlike the settlement path. Confirmed.
* **PAY-006** — `handle()`'s intake-catch re-read (:151-159) resolves the id but never
  re-checks `processed_at` before dispatching. Confirmed.
* **CHK-001 / ORD-001** — `DatabaseCheckoutSessionRepository::updateStatus` / `DatabaseOrderRepository::updateStatus`
  are id-only UPDATEs (no `WHERE status = expected`). Confirmed.
* **FIN-001 / FIN-003** — `ProcessPayout` locks nothing (plain `find` + pre-txn guard) and
  appends outbox + audit AFTER `transComplete()`. Confirmed.
* **OUT-001** — `OutboxEventRepository::markProcessing` is an id-only update; the processor
  never checks affected rows. Confirmed.
* **CRT-001** — `DecideApplication::handle` validates the status before the transaction and
  `update()` carries no expected status. Confirmed.
* **AUTH-001 / DEL-001** — `DatabaseIdentityTokenRepository::markConsumed` and
  `DatabaseDownloadGrantRepository::markRedeemed` are id-only updates. Confirmed.
* **MKT-001** — `EvaluateCoupon` counts are plain reads (no lock, no claim-time re-check);
  the redemption recorder inserts without limit enforcement. Confirmed.
* **CART-001** — `DatabaseCartRepository::deleteOlderThan` deletes by pre-selected ids without
  re-checking `updated_at < cutoff` at delete time. Confirmed.

## Design decisions (locked before implementation)

1. **TXN-001 helper — `Common\Tx\AtomicTransaction::run($context, $effects, ?$connection)`**
   with `Common\Tx\TransactionFailure` (`notOpened` / `silentFailure` / `commitRefused` /
   `commitAmbiguous`): transBegin false → typed notOpened; effects-phase throw → rollback +
   ORIGINAL exception re-thrown (existing domain exception surfaces preserved — all existing
   lanes stay green); `transStatus()` false → rollback + typed silentFailure (the previously
   silently-committed broken transaction now fails loud); `transCommit()` false → rollback +
   typed commitRefused; commit-time throw → typed commitAmbiguous (never claims success or
   rollback). `SettlePaymentSucceeded` keeps its own richer protocol (unchanged).
2. **PAY-001 — stable key = the session's own initiation idempotency key** (22-char base62,
   fits `payment_attempts.idempotency_key` VARCHAR(191); one session = one order = one attempt;
   PayPal-Request-Id becomes stable across retries as well). Fresh `OpaqueId` per burst removed.
3. **PAY-002 — reservation-model bound + namespaced anchor**: cumulative total counts every
   refund row NOT rejected (`requested|approved|processed` — a pending request reserves the
   money until it is explicitly rejected); bound = `requested + alreadyReserved <= paidTotal` in
   BOTH `ProcessRefund` and the webhook refund lane. Schema (forward migration, wave-2
   discipline): `refunds.provider` VARCHAR(50) NOT NULL DEFAULT '' backfilled from the parent
   payment transaction, then nullable composite UNIQUE `(provider, provider_refund_id)` —
   the ADR-0028 namespacing pattern; manifest regenerated deliberately.
4. **PAY-003 / PAY-006 — row locks at the same places the settlement protocol locks**:
   the failed path takes `payment_attempts` FOR UPDATE inside the (helper-wrapped) effect
   transaction and re-runs its guards on the canonical re-read; the webhook intake catch-path
   and the failed/refund effect paths re-check `processed_at` after taking the
   `payment_webhook_events` row lock (`lockForUpdate`, new repo method). The succeeded path
   already serializes through `SettlePaymentSucceeded` (unchanged).
5. **CAS discipline (CHK-001, ORD-001, FIN-001, CRT-001)**: the repositories' status writes
   become compare-and-set — expected-from status in the WHERE, affected-rows checked, `bool`
   returned; commands translate `false` into their existing typed transition failures
   (InvalidTransitionException / InvalidApplicationState). The expiry sweep keeps its
   guard-then-CAS posture with the pre-existing per-session skip.
6. **Atomic claims (OUT-001, AUTH-001, DEL-001)**: `markProcessing` → `claim(id, now, lease)`
   conditional on the row still being due (pending OR processing-with-elapsed lease) — the
   processor skips rows it lost; `markConsumed` / `markRedeemed` / `markExpired` become
   conditional (`WHERE consumed_at IS NULL` / `WHERE status = 'issued'`) returning bool;
   callers treat false as raced (ResetPassword/VerifyEmail → false result; RedeemGrant →
   re-read + guard → typed failure).
7. **MKT-001 — claim-time enforcement** (the race lives at the write): the recorder seam gains
   the coupon row lock + locking count reads (`ForUpdate` variants on MySQLi, plain on SQLite)
   and re-verifies global/per-user limits inside the caller's confirm transaction, throwing
   `Promotion\Domain\Exceptions\CouponExhausted` (new), which `ConfirmCheckout` translates to
   the existing buyer-safe `CouponNoLongerValid`. Evaluation stays a pure read (UX verdict).
8. **CART-001 — cutoff re-check at delete time**: the id scan moves INSIDE the transaction and
   both DELETE statements carry the strict cutoff predicate; an `@internal` re-check seam
   (`staleCartIds`) is unit-provable for the drift case (refreshed-between-scan-and-delete).

## Batches (one push at the end of the batch; local gate green before push)

| # | Commit (logical) | Findings | Files | Test lanes |
|---|---|---|---|---|
| 1 | feat(txn): 3-state atomic transaction helper | TXN-001 | `app/Common/Tx/{AtomicTransaction,TransactionFailure}.php` | unit `AtomicTransactionTest` (stub-connection begin/commit refusal + ambiguous; real silent-failure; rollback + original-exception pass-through) |
| 2 | fix(checkout/order/payment): helper applied + stable payment key | TXN-001, PAY-001 | `ConfirmCheckout`, `PlaceOrder`, `MutateOrderStatus`, `ProcessRefund` | ConfirmCheckout retry lane (one attempt per order after step-10 failure); existing lanes green |
| 3 | fix(payment): cumulative refund bound + namespaced provider anchor | PAY-002 | migration `2026-12-23-131000_RefundProviderNamespacing.php`, `Refund`, `RefundRepositoryInterface`, DB+memory repos, `ProcessRefund`, `ProcessWebhook`, `schema-contract.json` regen | bound lanes (second partial over the reservation refused, both writers); unique lane (two rows same (provider, provider_refund_id) rejected); webhook over-bound recorded-only |
| 4 | fix(payment): serialization locks on the failed + refund webhook lanes | PAY-003, PAY-006 | `PaymentWebhookEventRepositoryInterface` + DB/memory, `ProcessWebhook` | spy-lane (processed_at stamped between intake and lock → duplicate, no second effect); lock-for-update repo lane |
| 5 | fix(state): conditional transitions — checkout/order/payout/creator | CHK-001, ORD-001, FIN-001, CRT-001 | 4 repo interfaces + DB/memory repos + 5 commands | CAS lanes per repo (drift → 0 rows/false → typed failure) |
| 6 | fix(finance): payout serialization + in-transaction outbox/audit | FIN-001, FIN-003 | `ProcessPayout`, `PayoutRequestRepositoryInterface` + repos | failure-injection lane (outbox append throws → payout_transactions/ledger/status all rolled back) |
| 7 | fix(concurrency): atomic claims — outbox/tokens/grants/coupons/cart | OUT-001, AUTH-001, DEL-001, MKT-001, CART-001 | `OutboxEventRepositoryInterface` + processor, `IdentityTokenRepositoryInterface`, `DownloadGrantRepositoryInterface`, coupon repos + recorder, `DatabaseCartRepository` + `CleanupExpiredCarts` | claim-skip lane; token double-consume → false; grant CAS drift → typed; coupon limit race → CouponNoLongerValid + no redemption row; cart refresh-between-scan-and-delete survives |
| 8 | docs(audit): wave 3 ledger | — | ADR-0029, remediation ledger, SDD_LEDGER, PROGRESS, MEMORY | — |

## Verification gates (same as waves 1/2)

1. Local static PHP 8.4.13: `php vendor/bin/phpunit --testsuite Tests` + `--testsuite Security` green (SQLite lane).
2. Local `php tests/run-schema-contract-fixtures.php` + `php scripts/database/schema-contract.php --check-only` green.
3. Push → Actions main CI + schema-contract-matrix green on MySQL 8.4 + MariaDB 11.4.
