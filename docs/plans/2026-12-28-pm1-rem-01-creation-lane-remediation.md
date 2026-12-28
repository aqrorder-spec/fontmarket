# Batch Plan — PM1-REM-01: Money-Creation Lane Remediation (PM-AUD-01 findings, one code-carrying TDD batch)

**Date:** 2026-12-28 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** the user's "lanjut eksekusi" this session — continuing the recorded remediation sequencing (PM-AUD-01 deliverable §5.1 + master inventory §10: "PM1-REM-01 → PM-AUD-02 License+Delivery → …"), executed with the standing mandate: audit findings are remediated in a SEPARATE code-carrying batch class (TDD RED/GREEN, PK/FK audit), never inside an audit batch.
**Baseline:** `f5e419d` (PM-AUD-01 batch push closure record). Batch-start continuation recovery verified first-hand this session: the closure-note push's own lanes — CI **52312304494** (push) SUCCESS + Docs Audit Sync **52312381198** (workflow_run) SUCCESS. Code evidence floor: CI 52302164658 @ `e39cff6` (Tests 2135/9707 + 37 skips, Security 260/834, MysqlConcurrency 37/2291, gates 3× PASSED); every push since has been docs-only, proven by diff each time.

## 1. Batch nature

- **CODE-CARRYING remediation** of the three PM-AUD-01 code findings plus the three money-creation concurrency-lane gaps — the first implementation batch since `e39cff6`, riding the audit's own remediation checkpoints:
  1. **PM1-CART-01 (P3):** `DatabaseCartItemRepository::upsertQuantity` stale-read read-modify-write → transaction-wrapped conditional merge (the audit's portable-twin shape: statement-atomic `UPDATE … SET quantity = LEAST(quantity + :d, :capFloor)` + fallback INSERT with duplicate-key catch/retry through `Common\Persistence\UniqueKeyViolation`).
  2. **PM1-ORD-01 (P3):** `PlaceOrder` check-then-insert → duplicate-key translation around the placement boundary: `UniqueKeyViolation::onTable($e, 'orders')` → re-read by idempotency key → the graceful `OrderCreationResult(replayed: true)`; any other failure propagates unchanged (the classifier's verify-after-catch discipline).
  3. **PM1-CHK-01 (P4):** `updateCoupon`/`clearCoupon` gain the `WHERE status = expectedFrom` predicate + affected-rows verdict mirroring `updateStatus` (contract change on the interface + in-memory fake + both calling commands' typed-failure handling).
  4. **PM1-COV-01 (P3):** three new mysql-concurrency lanes — `CartUpsertConcurrencyTest`, `OrderPlacementConcurrencyTest`, `CheckoutExpiryConcurrencyTest` — every money-creation lane gets its real-DB proving lane (new `settle_child.php` modes driving the REAL commands: `cart-add`, `place-order`, `checkout-confirm`; the checkout sweep child mirrors `ExpireCheckoutSessionsCommand::run`'s exact loop body over the REAL repository seams — the loop has no application seam to drive).
- **Code paths:** `modules/Cart/Infrastructure/Repositories/DatabaseCartItemRepository.php` (upsert reshape), `modules/Order/Application/Commands/PlaceOrder.php` (translation arm), `modules/Checkout/Domain/Contracts/CheckoutSessionRepositoryInterface.php` + `DatabaseCheckoutSessionRepository.php` + `ApplyCouponToCheckout`/`RemoveCouponFromCheckout` (status-guarded coupon writes), `tests/_support/Checkout/InMemoryCheckoutSessionRepository.php` (fake mirrors the new contract), `tests/mysql-concurrency/**` + `settle_child.php` (three lanes + modes), the RED/GREEN test files under `tests/unit|integration`.
- **TDD RED/GREEN:** RED commit = the failing tests only (SQLite-observable REDs: the PlaceOrder stale-read double lane, the coupon-guard contract lanes; CI-MySQL REDs: the two race lanes against the old code) pushed and observed failing FOR THE INTENDED REASONS; GREEN commit = the implementation; every earlier failure flips.
- **PK/FK audit (the standing mandate):** zero migration paths expected in this batch — the fixes are query/shape level only; the cart triple UNIQUE, `orders.idempotency_key` UNIQUE, and `checkout_sessions` status columns all exist and are the load-bearing constraints the fixes lean ON. The Wave B matrix dispatch 52307914192 stands as the schema evidence unless a migration path appears (then: re-dispatch required).

## 2. Method

(1) RED-first: write every failing lane against the CURRENT baseline `f5e419d` and push to observe the intended failures (SQLite: Tests job lanes; MySQL: MysqlConcurrency job lanes — the F-10 discipline, env-gated skips stay honest); (2) implement the four surfaces exactly as the audit checkpoints prescribe; (3) GREEN: full local reasoning + CI `Tests`/`Security`/`MysqlConcurrency`/gates/`docs-audit-sync` lanes; (4) the concurrency lanes use INDEPENDENT child processes (one CI4 boot + one MySQL connection each) driving REAL commands with `ActorContextFactory::forUserId` + `Services::injectMock('actorContext')` — the payout-request child precedent; (5) closures: ledger rows + master inventory append + the required wording.

## 3. Acceptance criteria

1. CartUpsertConcurrencyTest: two parallel adds of the same triple → exactly ONE row, quantity = the MERGED value, no exception surfaced; PM1-CART-01 closed.
2. OrderPlacementConcurrencyTest: two parallel placements of the SAME idempotency key → exactly ONE order row, both writers get a valid result, at least one `replayed = true`, never an unbounded exception; PM1-ORD-01 closed.
3. CheckoutExpiryConcurrencyTest: two concurrent sweeps → exactly one move; sweep racing confirm → exactly one winner (the DB-state invariant: one session state, one order row iff confirmed, never both/neither); PM1-COV-01(a) closed.
4. Coupon writes state-guarded at the SQL level (predicate + verdict + typed failure on the raced path); PM1-CHK-01 closed.
5. Zero migration paths (PK/FK posture unchanged, re-verified by diff); HARN-01..08 frozen surfaces untouched (harness-harn09.yml untouched); no credentials; HARN-09 runtime stays OPEN/owner-blocked.

## 4. Push plan

Per the standing instruction (push saat batch task selesai): push 1 = plan + RED tests → poll CI for the intended RED evidence; push 2 = implementation + GREEN; push 3 = closure ledger rows + master inventory append + the required wording. No schema-contract dispatch (migration set unchanged; the Wave B 3/3-green evidence stands, re-proven by diff).
