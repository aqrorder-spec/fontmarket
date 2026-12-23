# ADR-0032 — P1-RF-01: cumulative coupon refund allocation

- **Status:** ACCEPTED (2026-12-24, financial P1 follow-up Batch A — plan
  `docs/plans/2026-12-24-financial-p1-refund-allocation.md`; instruction
  `FINANCIAL-P1-REFUND-FOLLOWUP.md` §2, baseline `main @ b1d2232`)
- **Context:** the financial P0 wave closed exact at the FULL-refund boundary, but the P1
  re-audit found the PARTIAL-refund path of `RecordRefundAdjustment` booked every event
  INDEPENDENTLY: per-creator `shares()` floors sum to at most the buyer amount (the remainder
  correction is capped at the buyer amount, so it can never cover the subsidy), and the
  platform subsidy reversal is `floor(R × D / T)` per event — many small refunds converge BELOW
  the one-equivalent-full-refund totals. Reproduction (fee=0): G=1000, D=100, T=900, payables
  333/667, R=10 → per-creator floors 3+7=10 and subsidy 1; the required creator-payable
  reversal is 11; the booked net ledger reduction was 9 against 10 buyer cash — one minor unit
  unreconciled, drifting with every further refund. Existing coupon tests covered a single
  creator only.

## Decisions

1. **Cumulative target + delta booking replaces per-event flooring.** Every
   `finance.refund_processed` event advances a cumulative buyer refund `R_c`
   (stored + event amount); the subsidy target is
   `D` at `R_c == T`, else `floor(R_c·D/T)`; the cumulative creator-reversal target is
   `R_c + subsidy_target(R_c)`; the booked movement is only the DELTA between the new
   cumulative allocation and the previously APPLIED cumulative allocation. Any partition of the
   same total refund — many small events, one aggregated event, any delivery order — converges
   to identical final totals (the P1 instruction's §2.4(1)–(6) verbatim).
2. **A durable order-level anchor owns the serialization AND the applied state.**
   New projection tables (NOT ledger facts — `ledger_entries` stays append-only, invariant 9):
   `finance_refund_allocations` (UNIQUE `order_id`; snapshotted captured total + discount for
   drift detection; the cumulative buyer-refund / subsidy-reversal / creator-reversal totals
   actually applied; a monotonic `allocation_version`) and
   `finance_refund_allocation_creators` (UNIQUE `(allocation_id, creator_id)`; the per-creator
   APPLIED cumulative state). `RefundAllocationRepositoryInterface::lockForOrder()` is the
   identity locking read (UNIQUE equality + `FOR UPDATE` on MySQLi, allocation row AND
   per-creator rows together — the F-06 snapshot-poisoning discipline: the per-creator rows
   MUST be part of the locking read, or a concurrent loser re-reads the pre-lock REPEATABLE
   READ snapshot and double-books). Cold anchor creation races resolve on the UNIQUE identity
   with one bounded redelivery retry.
3. **One AtomicTransaction boundary per event.** Idempotency check
   (`findByRefAndKind`, with the `source_key` UNIQUE as the physical backstop), the anchor
   lock, the delta computation, the ledger append, the allocation state advance and the audit
   row all commit together or not at all — a failed ledger append can never leave an advanced
   allocation state (and vice versa). The command returns 0 for skipped/held events exactly as
   the subscription contract expects; the audit row is the operator's queue.
4. **Deterministic allocation rule (database row order never consulted).** Creators are
   ordered ASCENDING `creator_id`; every non-final creator gets
   `floor(target·P_i/P_total)`; the FINAL (highest creator_id) creator receives the exact
   remainder — the allocated sum is always exactly the target, independent of item-row
   iteration order (the pre-P1 code's "last creator" was row-order dependent).
5. **Fail-closed DEC-010 scope.** Couponed snapshots with any fee>0 or tax>0 are HELD
   (audited `finance.refund_adjustment_held_unsupported_fee`, no booking, no state advance)
   until a separately approved formula exists; a non-platform coupon funding source is HELD
   (mirroring the settlement posture; legacy snapshots without the field settle under the
   ADR-0019 accepted platform policy); cumulative refunds past the captured total are HELD
   (`over_cap` — never clamped); anchor-vs-snapshot drift is HELD (`anchor_drift`); any
   negative or zero-total creator delta is HELD (`negative_delta` / `zero_delta` — corrupted
   state). Non-couponed orders keep the gross-share basis economics with the dormant-fee
   NEEDS_REVIEW posture (NOT reopened per the P1 instruction §1).
6. **P1 correction to the ADR-0028 source-key derivation: refund adjustments are anchored by
   `refund_ref`.** `LedgerTransaction::deriveSourceKey()` previously preferred `order_id`,
   which physically FORBADE a second partial refund of the same order (one
   `refund_adjustment:{orderId}` UNIQUE slot); the business fact is the refund OPERATION, so
   the kind now maps `refund_adjustment → refund_ref` first. Settlements stay
   `order_settlement:{order_id}`; payouts stay `payout:{payout_ref}`.

## Consequences

- The invariant `cumulative_buyer_refund == cumulative_creator_reversal −
  cumulative_promotion_expense_reversal` now holds EXACTLY at every cumulative point (fee=0 /
  tax=0 platform-funded scope), not only at the full-refund boundary.
- Repeated small refunds and one aggregated refund converge to identical final ledger totals;
  duplicate and out-of-order event delivery cannot double-book or miss movements
  (idempotency per `refund_ref`; the delta is cumulative-state-driven).
- Schema contract v4: 36 migration files, 60 module tables, 574 columns; the two new
  tables + uniques + FKs are fully covered; both teardown lanes (SQLite `Table` + MySQL lane)
  learned the new tables (the F-06 lesson).
- Evidence: unit lane (17 tests / 972 assertions incl. the audit repro, 3-creator,
  many-small convergence, partition equivalence, row-order determinism, fail-closed fee/tax,
  over-cap, drift, duplicate replay), SQLite integration lane (5 tests / 34 assertions: anchor
  lifecycle, boundary rollback, out-of-order/duplicate convergence, held outcomes on the REAL
  migrated schema), MySQL 8.4 concurrency lane (RA1 two distinct concurrent events serialized
  and exact; RA2 out-of-order convergence; RA3 duplicate no-op) — the lane skips locally
  (env-gated) and runs in CI.
- Operational recovery: held events (audit rows `finance.refund_adjustment_held_*`) stay
  unbooked until the underlying state is investigated and the event deliberately replayed;
  the allocation anchor is inspectable per order for reconciliation.
- Next: Batch B (P1-RF-02 refund operation identity + provider correlation) proceeds only
  after this batch's final Actions runs are green; then the Asset–S3 audit.
