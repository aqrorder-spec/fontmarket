# D17-BUILD-01 — the Tax / Compliance MVP root (WO §5; SPEC / PLAN / SDD)

**Trigger (the owner, 2027-01-02, verbatim):** "Tarif tax 11%, lanjutkan ke tax mvp." — the rate is OWNER-SUPPLIED (11%), and the directive classifies the domain's build: **SCOPE-D17 = MVP_REQUIRED** (the dialog answer the open scope row was waiting for).

**REA (first-hand, this session):** the money path is `total = subtotal − discount + fee + tax` at both `InitiateCheckout:118` and `ConfirmCheckout:249` (both read `CheckoutRules::TAX_MINOR_DEFAULT = 0`, the recorded DEC-008 TBD marker); `PlaceOrder:351` re-asserts the equation; `InitiatePayment:117` charges `order.total_minor`; `RecordOrderSettlement` books per-creator `gross_sales`/`platform_fee`/`creator_payable` + the F-03 `promotion_expense` leg, with the documented reconciliation equation `Σcreator_payable − Σpromotion_expense == captured total` (fee=0 posture); `RecordRefundAdjustment:235` carries the recorded fail-closed gate — **couponed snapshots with fee>0 OR tax>0 are HELD (DEC-010 scope, never guessed)**; ledger kinds/categories are PHP-validated string enums (schema CHECK-free), `LedgerAccount::deriveAccountKey` supports platform/creator only; `orders.tax_minor` + `checkout_sessions.tax_minor` columns ALREADY EXIST (pinned 0 since the first migrations).

## 1. SPEC — the MVP root, bounded by the owner-supplied rate (nothing else inferred)

**In scope (TAX-001's two halves):**
1. **`modules/Tax` — the 20th standalone root** (Search's no-own-tables precedent): `Domain/TaxPolicy` — the owner-supplied rate **`RATE_BPS = 1100`** and the pure compute `taxMinorFor(baseMinor) = intdiv(baseMinor × 1100, 10000)` (**floor**, the ADR-0024 commission `percentBps` precedent — no invented rounding-up policy; exact integer math, PRD §6.9 no-float); `Application/Queries/ResolveTaxRate` (returns the current rate — the seam the future effective-dated snapshot table plugs into; the single-rate MVP needs no table, and the LOCKED snapshot is the order's own `tax_minor` value); `Config/Services` (register() no-op — consume-only module) + `Config/Routes` (the aggregator include, no HTTP surface — the rate is code-decided, changes ride code+lanes). **NO Database directory: zero new tables — the schema contract stays v8.**
2. **Checkout consumes the Tax read contract** (the discovery's allowed direction): `InitiateCheckout` + `ConfirmCheckout` compute `tax = TaxPolicy::taxMinorFor(subtotal − discount)` — the **post-discount paid base** (the buyer's merchandise base; fee excluded — FEE=0 by DEC-010) — and the confirm-time value **locks into `checkout_sessions.tax_minor` / `orders.tax_minor`** (the columns' first nonzero writers; "snapshot pajak terkunci saat checkout"). `CheckoutRules::TAX_MINOR_DEFAULT` is DELETED (superseded by the owner-supplied rate; the dead-constant class the A9 recipe forbids).
3. **Finance books the separate tax-liability leg** (TAX-001's "pemisahan liabilitas pajak di ledger — never mixed with creator royalty"): `RecordOrderSettlement`, when the order snapshot's `tax_minor > 0`, appends a platform-account `LedgerEntry::CREDIT tax_liability` (a NEW `LedgerEntryCategory::TAX_LIABILITY = 'tax_liability'`, PHP enum — schema CHECK-free stays); the reconciliation equation EXTENDS to `Σcreator_payable − Σpromotion_expense + Σtax_liability == captured total` (fee=0); the audit row carries `tax_minor`. The creator royalty math is UNTOUCHED (tax never touches creator accounts — the SSOT's own rule).
4. **Refund reverses the tax liability, non-couponed orders** (mirroring the approved F-03 subsidy-reversal shape): a `RefundAllocationMath::taxTarget(cumulativeAfter, taxMinor, capturedTotal)` twin of `subsidyTarget`; the reversal books the platform `tax_liability` DEBIT delta. **The couponed+tax gate stays EXACTLY as recorded** (fee>0 or tax>0 on a couponed snapshot → HELD per DEC-010 — with 11% on every order that means couponed-order refunds hold for manual review; the recorded scope, never silently weakened).
5. **Currency-agnostic application** (the MVP posture per the single-rate directive): the rate applies to every checkout in the order's own currency/minor units; jurisdiction/nexus/invoice-numbering-law/filing are NEVER inferred (the DO-NOT-IMPLEMENT list stands) — invoices themselves are STAGED (they need the owner's numbering policy).
6. Lanes: unit (the rate math: floor, zero-base, overflow-safe) + integration (confirm locks 11% end-to-end; the settlement tax leg + the extended reconciliation equation; the non-couponed refund's proportional tax reversal; the couponed+tax refund STILL HOLDS — a characterization pin of the recorded scope) + the churned-lane resync (every money assertion through real checkout gains the 11% — the honest consequence of the owner's decision).

**Out of scope (staged, recorded):** the effective-dated `tax_rate_snapshots` table (the first rate CHANGE needs it; today there is exactly one owner-supplied rate); invoices + numbering law (owner policy); creator tax documentation (DEC-027: not collected at launch); withholding (DEC-011 owner-side, stays 0); jurisdiction/nexus scoping (owner legal policy); the refund formula for couponed+tax orders (DEC-010 — stays fail-closed HELD).

## 2. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Phase-1 records: SCOPE-D17 → MVP_REQUIRED (dialog provenance) + DEC-026 rate amendment (11% owner-supplied) + this plan + self-test resync | packet + register validators green locally |
| 2 | The module + the three seams (Tax compute at checkout; the settlement tax leg; the refund reversal twin) + the enum additions | RED lanes first where behavioral (settlement leg, refund reversal, confirm lock) |
| 3 | The lane churn: full local suite run → every failure read → expected values recomputed with the 11% (never a semantic weakened) | full suite: only the two recorded instrument deltas |
| 4 | Commit + push (PAT, per batch) | CI + Matrix + Smoke + Sync read step-by-step |
| 5 | Docs closure: register D17 IMPLEMENTED + module_root; SCOPE-D17 exits the packet (34 rows; the log preserves the record); machine registry row 17; inventory block; Lessons; PROGRESS; memory | all validators + §10.2 green at the evidence commit |

## 3. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| Rate = a code-decided constant (1100 bps) | no snapshot table this batch | ONE owner-supplied rate needs no effective-dating; the order's own `tax_minor` IS the locked snapshot; the table ships with the first rate change |
| Tax base = subtotal − discount | the paid merchandise base | the buyer pays that base; fee excluded (DEC-010 FEE=0) |
| Rounding = floor (intdiv) | the commission `percentBps` precedent | no invented rounding-up policy; exact integer math |
| Currency-agnostic rate | applies in the order's currency/minor units | the owner supplied ONE rate; currency scoping would be an inference |
| `tax_liability` as a platform-side CREDIT category | PHP enum value only | the ledger kinds/categories are VARCHAR + PHP-validated (schema CHECK-free); the liability is owed onward — never revenue, never mixed with creator royalty |
| Non-couponed refund reversal = the subsidy-reversal twin | `taxTarget(cumulative, tax, T)` | the approved F-03 shape mirrored; the couponed+tax gate UNTOUCHED (DEC-010's recorded scope) |
| No new permission/CLI/HTTP surface | the rate is code-decided | rate changes ride code + lanes; no operator surface without a policy need |
| Contract stays v8 | zero new tables/columns | the tax_minor columns have existed since the first migrations; only PHP enums change |

## 4. Acceptance criteria

- [x] Every behavioral family RED→GREEN where observable (settlement leg, refund reversal, confirm lock).
- [x] Full local suite: only the two recorded instrument deltas; Security green.
- [x] NO schema path (contract v8 / 46 migrations / 80 tables unchanged — the PK/FK posture untouched by construction); the ledger enum additions are PHP-only.
- [x] The reconciliation equation extended + laned (payable − promo + tax_liability == captured).
- [x] The couponed+tax refund gate stays fail-closed HELD (a characterization lane pins it).
- [x] No jurisdiction/nexus/invoice/filing claim anywhere; no owner gate closed (the 8 remaining scope rows + 21 policy rows untouched).
- [x] CI + Sync green at the evidence commit, read step-by-step.
