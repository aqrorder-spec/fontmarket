# ADR-0029 — Atomic & transaction foundation (audit wave 3)

- **Status:** ACCEPTED (2026-12-23, audit `a9d1743c` remediation — TXN-001, PAY-001..003, PAY-006, CHK-001, ORD-001, FIN-001/003, OUT-001, CRT-001, AUTH-001, DEL-001, MKT-001, CART-001). Wording amended 2026-12-26 (FIN-CP02/F08 corrections to Decisions 3 & 4 — see the dated amendment notes).
- **Context:** the production-readiness audit's wave 3: the money-critical commands
  committed with unchecked `transCommit()` returns (a silently-failed statement was
  COMMITTED — the "3-state" discipline existed only in `SettlePaymentSucceeded`),
  the payment idempotency key was regenerated per confirm retry (a second provider
  session for one order), refund amounts were bounded only against the paid total
  (two parallel partial refunds could jointly exceed it), the webhook failed/refund
  lanes wrote without the settlement protocol's locks, status writes everywhere were
  id-only UPDATEs (no compare-and-set), one-time tokens/grants/outbox rows/coupon
  slots were claimed non-atomically, and the cart TTL cleanup deleted by pre-selected
  ids without re-checking the cutoff.

## Decisions

1. **The reusable 3-state boundary — `Common\Tx\AtomicTransaction::run()` + `TransactionFailure`.**
   One helper generalizes the session-19 settlement protocol for every money command:
   refused begin → typed `notOpened`; effects-phase throw → rollback + the ORIGINAL
   exception re-thrown (domain exception types stay observable — no existing lane
   breaks); `transStatus()` false → rollback + typed `silentFailure` (the previously
   silently-committed broken transaction now fails loud); `transCommit()` false →
   rollback + typed `commitRefused`; a thrown commit → typed `commitAmbiguous`
   (never claims success, never claims rollback). Applied to `ConfirmCheckout`,
   `PlaceOrder`, `MutateOrderStatus`, `ProcessRefund` (both movements),
   `ProcessWebhook` (failed + refund lanes), `ProcessPayout`, `DecideApplication`.
   `SettlePaymentSucceeded` keeps its own richer protocol unchanged.
2. **PAY-001 — the payment idempotency key is the session's own initiation key**
   (22-char base62; one session = one order = one payment attempt): a confirm retry
   after a step-10 persistence failure replays the SAME payment attempt through the
   stable key — never a second provider session for one order; the PayPal
   `PayPal-Request-Id` header becomes stable across retries as well.
3. **PAY-002 — the cumulative-refund bound is a reservation model + a namespaced
   anchor.** `refundedTotalMinorFor()` sums every NON-rejected refund of the verified
   transaction (a requested refund RESERVES the money until explicitly rejected);
   `ProcessRefund` — its sole production caller — bounds each NEW refund against the
   unrefunded remainder. *(FIN-CP02/F08 correction, 2026-12-26: the original wording
   said "both refund writers (`ProcessRefund`, the refund_processed webhook lane)
   bound the new refund against the unrefunded remainder" — drift: the webhook refund
   lane never opens a NEW reservation, it only converges an existing OPEN one
   through the exact-identity ladder, so the cumulative bound lives in `ProcessRefund`
   alone. The invariant itself holds — no new reservation, no over-refund path.)*
   Schema: `refunds.provider`
   (backfilled from the parent transaction — the ADR-0028 namespacing pattern) +
   composite UNIQUE `(provider, provider_refund_id)` — the physical double-refund
   backstop and the webhook movement-replay anchor (`findByProviderRefundId`).
4. **PAY-003/PAY-006 — the settlement protocol's locking discipline applied to the
   remaining webhook lanes.** `payment_failed`: attempt-row `FOR UPDATE` + canonical
   re-read (a racing delivery that already applied the failure closes processed with
   zero second writes; a racing settlement wins and the failure records only). The
   intake catch-path RE-CHECKS `processed_at` after the duplicate-key re-read; the
   failed/refund lanes take the webhook-row lock (`lockForUpdate` seam) and re-check
   the disposition under it — the audit's exact "second request re-reads the first
   row and still dispatches" race closes. The refund lane resolves movement replays
   through the composite anchor BEFORE the exact-identity correlation ladder
   and the finalizer's guarded transition. *(FIN-CP02/F08 correction, 2026-12-26:
   the original wording said "BEFORE the bound check" — drift: the webhook refund
   lane contains no bound check at all; a movement replay resolves through the
   composite anchor (`findByProviderRefundId`) into the recorded-only/no-effect
   arm, and the finalizer's exact-identity agreement (expected amount/currency/
   capture against the OPEN row) is the lane's guard. The cumulative cap stays in
   `ProcessRefund`.)*
5. **Conditional state transitions (compare-and-set).** `updateStatus` on checkout
   sessions, orders, payout requests (+ `CreatorApplicationRepository::update` with
   `$expectedStatus`) carries the expected source status in the WHERE and reports
   affected rows: a raced row moves NOTHING and the caller surfaces the existing
   typed transition failure (`InvalidTransitionException` / `InvalidApplicationState`).
   `ProcessPayout` additionally locks the payout-request row and re-runs its guard
   on the canonical post-lock state (FIN-001); its outbox append + audit record moved
   INSIDE the boundary (FIN-003 — the pre-wave-3 append-after-commit could leak
   `finance.payout_completed` for a payout whose writes rolled back; every other
   money command already appended inside).
6. **Atomic claims.** `OutboxEventRepository::claim()` (pending OR lease-elapsed
   processing; a lost claim SKIPS the row — never republishes under a foreign claim);
   `markConsumed` conditional on `consumed_at IS NULL` (exactly one of two parallel
   one-time-token requests lands); `markRedeemed`/`markExpired` conditional on
   `status='issued'` (a redemption is never double-applied nor overwritten by the lazy
   expiry; `RedeemGrant` re-reads and surfaces the typed failure on a lost claim);
   the coupon recorder is the CLAIM — coupon row lock + LOCKING counts
   (`countGlobal/UserRedemptionsForUpdate`: SELECT … FOR UPDATE reads the LATEST
   committed ledger, not the REPEATABLE READ snapshot) inside the confirm boundary,
   refusing `CouponExhausted` which Checkout translates to the buyer-safe
   `CouponNoLongerValid`; `deleteOlderThan` re-selects the still-stale ids INSIDE the
   transaction and the DELETE statements carry the cutoff predicate (a cart refreshed
   between scan and delete survives).
7. **What stays unchanged:** `SettlePaymentSucceeded`'s own protocol (the succeeded
   lane already serialized — session-19 F-10); the MySQL 8.4 concurrency suite's
   five lanes (all still green through the shared code paths); the frozen
   cross-module seams (the additive repo methods are implementation-side; the
   `CouponRedemptionRecorderInterface` signature itself is untouched).
   PAY-005 (PayPal server-side capture) stays wave 4.

## Consequences

- Over-refunding is impossible by construction; duplicate webhook deliveries and
  duplicate refund movements close as duplicates/no-effects; a raced order, checkout
  session, payout, application, grant, token, outbox row or coupon slot moves
  exactly once; a broken statement never commits silently.
- Interface additions (`lockForUpdate`, `claim`, CAS returns) ripple into the
  repository fakes; the in-memory fakes mirror the conditional semantics so the unit
  lanes assert them.
- SQLite degrades every `FOR UPDATE` to a plain re-read inside the caller's open
  transaction (storage-level serialization already holds there); the MySQL/InnoDB
  row locks are exercised by the CI lanes, the same discipline as the session-19
  concurrency suite.
- The schema-contract manifest was regenerated deliberately for the refunds
  namespacing migration (33 fingerprints / 543 columns / 53 unique assertions).
