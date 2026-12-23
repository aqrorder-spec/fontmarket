# Financial P1 Follow-up Batch A — P1-RF-01: cumulative coupon refund allocation (2026-12-24)

> Superpowers pipeline deliverable (REA → this plan → TDD → review → push-per-batch).
> Audit baseline: `main` @ `b1d223235ff0fd394b3501d7e306a20e0f3b0f3a` (financial P0 wave CLOSED).
> Source instruction: `FINANCIAL-P1-REFUND-FOLLOWUP.md` §2 (P1-RF-01), uploaded 2026-12-24.
> Execution order per the instruction §1: Batch A (this document) FIRST, Batch B (P1-RF-02)
> only after A's final Actions runs are green. One work item at a time.

## 1. REA-verified defect (against b1d2232)

`RecordRefundAdjustment::splitPerCreator()` + the subsidy leg book EVERY refund
event INDEPENDENTLY:

- the per-creator `shares()` floors sum to at most the buyer amount (`R`), never
  `R + subsidy` — the remainder correction is capped at `R - sum(floors)`, so the
  subsidy gap can never be closed by per-event rounding;
- the platform subsidy reversal is `floor(R × D / T)` PER EVENT — many small
  partial refunds then sum to LESS than one equivalent full refund's `D`.

Reproduction (the instruction's numbers, fee=0): `G=1000, D=100, T=900,
P_A=333, P_B=667, R=10` → per-creator floors `3 + 7 = 10` and subsidy `1`;
the required creator-payable reversal is `R + S = 11`; the booked net ledger
reduction is `10 - 1 = 9` while buyer cash returned is `10` — one minor unit
unreconciled, drifting further with every subsequent small refund.

Existing coupon tests cover a SINGLE creator only; nothing exercises a
multi-creator couponed allocation where per-creator floors accumulate.

## 2. Required accounting invariant (instruction §2.3, fee=0/tax=0 platform-funded scope)

```
captured_total T = gross_creator_payable G - platform_coupon_subsidy D

cumulative_buyer_refund R_c = cumulative_creator_payable_reversal - cumulative_promotion_expense_reversal
```

A full refund (`R_c == T`) must reverse the ENTIRE originally booked creator
payable and the ENTIRE discount. DEC-010 boundary: non-zero fee/tax coupon
snapshots are NOT covered by any formula — they FAIL CLOSED (held with an
auditable record), never guessed.

## 3. Remediation design — cumulative target + delta booking

### 3.1 New persistence (migration `2026-12-24-170000_AddFinanceRefundAllocations`)

1. `finance_refund_allocations` — the order-level cumulative allocation
   projection AND the Finance serialization anchor:
   `id` PK, `order_id` UNIQUE (uk `uk_finance_refund_allocations_order_id`,
   FK→orders), `currency CHAR(3)`, snapshotted `captured_total_minor` +
   `discount_minor` (drift detection), `cumulative_buyer_refund_minor`,
   `cumulative_subsidy_reversal_minor`, `cumulative_creator_reversal_minor`,
   `allocation_version` (incremented per applied operation), `created_at`,
   `updated_at`.
2. `finance_refund_allocation_creators` — per-creator APPLIED cumulative
   state: `id` PK, `allocation_id` FK→finance_refund_allocations,
   `creator_id` FK→users, `applied_reversal_minor`,
   UNIQUE `(allocation_id, creator_id)` (`uk_finance_refund_allocation_creators`),
   `created_at`, `updated_at`.

Both tables are append/update projections of the ledger application (NOT
append-only ledger facts) — the ledger itself stays append-only; the anchor
is authoritative state for "how much has Finance applied so far", exactly the
"cumulative projection/anchor table" the instruction §2.4(8) permits, with its
migration, unique constraints, and schema-contract coverage.

### 3.2 Pure allocation math — `Modules\Finance\Domain\Services\RefundAllocationMath`

```
subsidy_target(R_c)  = D                                    when R_c == T
                      = intdiv(R_c * D, T)                  otherwise
creator_target(R_c)  = R_c + subsidy_target(R_c)            [couponed, fee=0/tax=0]
creator_target(R_c)  = R_c                                  [non-couponed: D = 0]

allocate(target, basis P_i): creators sorted ASCENDING creator_id; every
non-final creator gets intdiv(target * P_i / P_total); the FINAL creator
(highest creator_id) gets target - sum(floors) — the sum is ALWAYS exact and
independent of item-row order.
```

Scoped to the accepted platform-funded, fee=0/tax=0 posture (§2.3 scope note).

### 3.3 Command rewrite — `RecordRefundAdjustment`

ONE `AtomicTransaction::run()` boundary per event; inside it, IN order:

1. idempotency check `findByRefAndKind(refundRef, refund_adjustment)` (the
   physical backstop stays the `source_key` UNIQUE — a racing duplicate
   append collides, rolls back, and is redelivered);
2. **the anchor**: `RefundAllocationRepositoryInterface::lockForOrder(orderId)`
   — IDENTITY locking read (UNIQUE `order_id` equality + `FOR UPDATE` on
   MySQLi, both the order row and its creator rows; plain reads on the SQLite
   lane). Null → cold-create (the UNIQUE order_id backstops the insert race).
   Snapshot-poisoning rule (F-06 lesson): the per-creator applied rows are
   loaded AS PART OF the locking read, so the loser of a concurrent race
   always reads the winner's committed cumulative state;
3. gating (fail CLOSED = audit `finance.refund_adjustment_held*` + log +
   return 0, no ledger append, no state advance):
   - couponed (`D > 0`) with ANY item fee > 0 or order `tax_minor` > 0 →
     HOLD (unsupported policy until DEC-010 ratifies a formula);
   - couponed with an explicit non-platform `funding_source` → HOLD (mirrors
     the settlement posture; legacy snapshots without the field settle under
     the ADR-0019 accepted platform policy, logged);
   - anchor drift: stored `captured_total_minor`/`discount_minor` disagree
     with the immutable snapshot → HOLD (never clamp);
   - `R_c_after = stored_cumulative + amountMinor` outside `[0, T]` → HOLD;
   - any per-creator delta `alloc_after_i - applied_i < 0` or total creator
     delta ≤ 0 → HOLD (monotonicity means a healthy fresh event always books a
     positive total delta; anything else is corrupted state);
4. cumulative computation: `subsidy_after = subsidy_target(R_c_after)`,
   `subsidy_delta = subsidy_after - stored`, per-creator
   `alloc_after = allocate(creator_target(R_c_after), basis)`,
   `delta_i = alloc_after_i - applied_i`;
5. entries in ONE refund_adjustment ledger transaction (kind
   `refund_adjustment`, `refund_ref` = the event's business identity):
   per creator with `delta_i > 0`: creator account DEBIT refund `delta_i` +
   platform account CREDIT refund `delta_i` (mirror); subsidy
   `delta > 0`: platform account CREDIT promotion_expense `subsidy_delta`;
   non-couponed basis = gross shares (unchanged economics, now
   cumulative-exact and deterministically ordered);
6. `saveApplied(new cumulative state)` + audit
   `finance.refund_adjustment_recorded` with `cumulative_before/after`,
   `subsidy_delta`, `creator_reversal_delta`, `allocation_version` — the
   SAME database transaction (CI4 nested transStart is a depth no-op; the
   outermost AtomicTransaction owns the commit).

### 3.4 Non-couponed orders

Economics unchanged (gross-share basis, no subsidy leg; the dormant
fee-asymmetry keeps its existing NEEDS_REVIEW posture — NOT reopened per the
instruction §1). Behavior upgrades: cumulative-exact (allocation depends only
on `R_c`, not per-event flooring) and deterministic (ascending creator_id
remainder rule replaces "last item-row iteration order").

## 4. Test plan (red → green)

### 4.1 Unit (`tests/unit/Modules/Finance/RecordRefundAdjustmentTest.php`)

New in-memory fake `InMemoryRefundAllocationRepository`
(tests/_support/Finance). Cases:
- the instruction's two-creator repro → creator reversal 11 (3+8), subsidy
  reversal 1, net buyer 10;
- three creators, uneven shares, multiple fractional remainders;
- many small partial refunds reaching `T` → final creator reversals equal the
  original payables EXACTLY and final subsidy equals `D`;
- different partitions of the same total → identical final cumulative totals;
- item rows shuffled → identical allocation (determinism);
- full refund AFTER partial refunds books only the remaining deltas;
- fee>0 / tax>0 coupon snapshots → held (0, audit row, no entries);
- duplicate `refund_ref` replay → no second transaction/entries;
- non-couponed existing expectations preserved (600/400 split).

### 4.2 Integration (SQLite lane, REAL migrated schema)

`tests/integration/Modules/Finance/RefundAllocationAnchorTest.php`:
- anchor row + creator rows lifecycle on the REAL tables (UNIQUEs reject
  duplicates);
- the serialized boundary: allocation row + ledger append + audit commit
  together (failure of the ledger append leaves NO allocation state advance);
- out-of-order/duplicate event delivery converges (late older event books
  only its cumulative delta — never a re-application of its amount).

### 4.3 MySQL 8.4 concurrency lane (CI)

New `tests/mysql-concurrency/RefundAllocationConcurrencyTest.php` + child mode
`finance-refund` in `settle_child.php` driving the REAL
`RecordRefundAdjustment::handle()` (the refundHandler contract: one bounded
outbox-redelivery retry on a cold-create collision):
- two DISTINCT concurrent refund events for the SAME couponed order
  (doc repro numbers) → serialized on the anchor; final ledger totals exact
  (creator reversal 11, subsidy 1, one txn per refund_ref);
- out-of-order: the larger cumulative event processed first, the smaller
  delivered late → the late event books only its delta; totals converge;
- teardown list extended with the two new tables (F-06 lesson).

## 5. Schema contract (hand regen, MEMORY recipe)

`expected_tables` + `finance_refund_allocation_creators` +
`finance_refund_allocations`; `required_columns` for both (17 new columns →
574 total); `required_unique_indexes` + the two new uniques;
`required_foreign_keys` + order/creator/allocation FKs;
`migration_files` + the new file + its git blob sha1; counts 36 files /
60 tables / 574 columns; `migration_source` text updated. Validated locally
by `--check-only` + `tests/run-schema-contract-fixtures.php` (no local MySQL).

## 6. Docs ledger + release gate

PROGRESS + SDD_LEDGER rows with run IDs; MEMORY bullet; TRACEABILITY row;
ADR-0031 (cumulative refund allocation + anchor) + ADR index. Local full
`Tests` + `Security` suites green → push → monitor the Actions run (BOTH
halves of the batch rule) → record evidence → Batch B.
