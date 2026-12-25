# FIN-CP02/F01 Remediation — `coupon_snapshot` Projection Over the Production Order-Snapshot Seam

- **Batch:** FIN-CP02-F01-REM (finding F01, severity P1)
- **Date:** 2026-12-25 · **Baseline:** `main @ 0d2b208` (clean, pushed, CI `51786821137` GREEN)
- **Source finding:** [docs/audit/FIN-CP02/REA-MAP.md](../audit/FIN-CP02/REA-MAP.md) §9 F01; [FIN-CP02-REPORT.md](../audit/FIN-CP02/FIN-CP02-REPORT.md) §4 disposition: *"Remediation batch required (add the field to the projection + flip the REC-11 assertion + coverage)"*
- **Discipline:** spec-first + TDD (red before green); audit-only lineage ends here — this batch is the sanctioned source change.

---

## 1. Problem (REA re-verified at `0d2b208`)

The F-03 funding-source HOLD guards are unreachable over the production read seam:

```
ConfirmCheckout.php:224  $couponSnapshot = $couponEvaluation->snapshot   (array, incl. funding_source)
  → PlaceOrderRequest.couponSnapshot (array)
  → PlaceOrder.php:107-108  json_encode($request->couponSnapshot, JSON_THROW_ON_ERROR)
  → orders.coupon_snapshot  (JSON string; migration 2026-12-21-165000; OrderModel::allowedFields:58;
                             DatabaseOrderRepository SELECT:37 — the column IS read)
  → Order::fromRow  hydrates couponSnapshot (string|null)                ✔ correct
  → OrderSnapshotQuery::snapshotFor()  lines 81–96 field list            ✘ OMITS coupon_snapshot
  → RecordOrderSettlement.php:119-124  $snapshot->order['coupon_snapshot'] ?? null
                                       is_array(...) ? ... : null       → always null
  → discount>0 + funding_source==''  → legacy-empty branch → ADR-0019 platform policy
```

Same starvation in `RecordRefundAdjustment.php:514-517` (`fundingSource()`). Result (FIN-INV-06 verdict): an order whose stored snapshot actually carries `funding_source: 'merchant'` still settles under the platform policy — the invariant cannot fire when a non-platform source appears. Currently harmless only because `Coupon::snapshot()` hardcodes `FUNDING_SOURCE_PLATFORM`.

**Why lanes stayed green (the mask):** unit tests inject snapshots already containing the field (`RecordOrderSettlementTest::couponedSnapshot()` — an array), so the guard is unit-proven while the production seam starves it. REC-11 (`FinancialReconciliationInvariantTest`) documents the live posture and was pre-committed to flip with this batch.

## 2. Fix design

**One seam change:** `OrderSnapshotQuery::snapshotFor()` emits

```php
'coupon_snapshot' => $this->decodeSnapshot($order->couponSnapshot),
```

- **Always an array** — same decode pattern as the item `license_snapshot` (`decodeSnapshot()`): NULL → `[]`, malformed JSON → `[]` (read path never parse-fails).
- Guards are **unchanged**: their `is_array(...)` check now receives the decoded array; `funding_source` becomes visible; unknown values HOLD; absent/legacy values keep the documented ADR-0019 platform posture.
- **Decode posture recorded:** malformed JSON degrades to the legacy-empty branch. The writer is `json_encode(..., JSON_THROW_ON_ERROR)` — production rows are valid JSON or NULL, so the degrade path guards read-path robustness only; it is NOT a new money behavior (recorded here, not a new finding).
- **Consumers of the new key:** only the two funding guards read `order['coupon_snapshot']` (grep-verified); License/Payment consumers are unaffected. Adding a key is additive on a frozen data-bag seam.
- **No migration:** the column exists under contract since `2026-12-21-165000`; `OrderModel::allowedFields` and the repository SELECT already include it. **PK/FK property audit (standing instruction): N/A — zero schema paths touched; migrations:gate manifest and Schema Contract Matrix unchanged (matrix@`51784007481` remains valid for the lineage).**

Docblock updates (comment-only): `OrderSnapshotQuery` projection description and the `OrderWithItems` `$order` field enumeration gain `coupon_snapshot (decoded array)`.

## 3. TDD plan (red → green)

1. **T1 (new integration lane, runs SQLite locally + MySQL 8.4 in CI):** `tests/integration/Modules/Order/OrderSnapshotProjectionTest.php` — the REAL `OrderSnapshotQuery` over the REAL `DatabaseOrderRepository`/`DatabaseOrderItemRepository`:
   - couponed order (stored JSON) → `order['coupon_snapshot']` is the decoded array, `funding_source` visible;
   - non-couponed order (NULL) → `[]`;
   - lookup by order **number** carries the field too (the refund lanes resolve by reference).
2. **T2 (flip, pre-committed by the audit):** `FinancialReconciliationInvariantTest::testREC11UnknownFundingSourceIsNotHeldOverTheProductionSeam` → renamed `...IsHeldOverTheProductionSeam`: `handle() === 0`, `finance.settlement_held_unknown_funding` present, creator balance 0, order promotion_expense 0 (zero ledger movement). Docblock updated to the remediated posture.
3. **T3 (kept, comment refreshed):** the guard-level REC-11 test (stub query) stays as reachability evidence — both lanes now HOLD.
4. **T4:** `RecordOrderSettlementTest` unchanged — its injected-array fixtures remain valid guard evidence.

**Red proof:** T1 + T2 fail against the unpatched seam (T1: key absent; T2: settles 1). **Green:** apply the §2 one-line fix; T1/T2 pass; full suite unchanged elsewhere.

## 4. Acceptance criteria

1. T1/T2/T3 green on the real seams (SQLite locally; MySQL 8.4 in CI).
2. Full local gate: `Tests` + `Security` suites green (SQLite lane; MySQL-only lanes env-gated skip as always — skips never claimed as MySQL evidence).
3. CI green on the pushed batch (MySQL 8.4; migrations:gate inventory/pre/post PASS unchanged; composer audit + vite unchanged).
4. Zero behavior change beyond the projection field: guards, allocations, ledger math, schema — untouched.
5. Ledger rows recorded: SDD_LEDGER, PROGRESS, MEMORY; F01 marked CLOSED (remediated) in the FIN-CP02 record trail.

## 5. Out of scope (owner-side, never implied by this batch)

F02/F03/F04/F05/F06/F07 remediation candidates; F14 + PD-01..04 policy decisions; all PRODUCTION_GAPS_DEFERRED items (live PayPal/bank/S3, production DB/secrets, thresholds/SLOs).

## 6. Evidence plan

Local: phpunit `Tests` + `Security` (SQLite). Push at batch completion (standing instruction), then monitor CI to GREEN and record run ids in PROGRESS/MEMORY/SDD rows.
