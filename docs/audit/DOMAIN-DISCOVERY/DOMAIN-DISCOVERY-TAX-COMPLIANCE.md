# Domain Discovery — Tax / Compliance (register row D17)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 17) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

At audited SHA 88d0ffd there is no Tax/Compliance domain and almost no vocabulary: genuine hits for `vat`, `ppn`, `gst`, `tax_rate`, `tax_id`, `jurisdiction`, `w-8`, `w-9` in `app/ modules/ tests/` PHP are ZERO (the raw `vat`/`gst`/`tax` grep counts are substring noise — "pri-vat-e", "Se-tt-ingS-tore", "Ta-xonomy"; the top `tax` file is `modules/Catalog/Presentation/AdminTaxonomyController.php`). What exists are three deliberate extension points, all pinned to 0 by owner-undecided policy: `checkout_sessions.tax_minor` and `orders.tax_minor` columns (default 0, comment "DEC-008: 0 default, TBD policy"), `CheckoutRules::TAX_MINOR_DEFAULT = 0` (`modules/Checkout/Config/CheckoutRules.php:57`) consumed uncomputed at `InitiateCheckout.php:117` and `ConfirmCheckout.php:249,484`, and `FinanceRules::WITHHOLDING_SECONDS = 0 // TBD` (`modules/Finance/Config/FinanceRules.php:45-49`). The Finance ledger `kind` enum (`order_settlement|refund_adjustment|payout|reversal|adjustment`, migration lines 159-162) has NO tax-liability kind and there is no `tax:{currency}` account, so SSOT TAX-001's "tax liability separated in the ledger" (§12 row 17) is ABSENT. Recorded: master inventory §2 row 17 `NO MODULE ROOT FOUND`; register CSV row D17 `OWNER_DECISION_REQUIRED`/`NO_ROOT`.

## 2. Evidence searched

| Search / artifact | Pattern or path | Hits (genuine) |
|---|---|---|
| grep code | `\bvat\b\|\bppn\b\|\bgst\b\|tax_rate\|tax_id\|jurisdiction\|w-8\|w-9` | 0 |
| grep code | `invoice` | 1 — `modules/Payment/Domain/Services/RefundCaptureIdentityPolicy.php:23` (PayPal refund identity field list incl. `invoice_id`; provider plumbing, not a tax invoice) |
| grep code | `withholding\|kyc` | `modules/Finance/Config/FinanceRules.php:10` (docblock: "withholding period and KYC gates are deferred to the Product Owner"), `:45-49` (`WITHHOLDING_SECONDS = 0 // TBD`, "not enforced") |
| grep code | `tax_minor\|TAX_MINOR_DEFAULT` | `2026-12-18-060000_CreateCheckoutSessions.php:88-94` (default 0, "DEC-008: 0 default, TBD policy"), `2026-12-18-070000_CreateOrderTables.php:97`, `CheckoutRules.php:57`, `InitiateCheckout.php:117`, `ConfirmCheckout.php:249,484`, `CheckoutSession.php:42-43,61` |
| ledger kinds | `2026-12-18-110000_CreateFinanceTables.php:159-162` | `order_settlement\|refund_adjustment\|payout\|reversal\|adjustment` — no tax kind |
| retention | `retention` in code | `app/Config/Tasks.php:71-72` (`retention:prune-analytics` daily 04:00) + Payment idempotency-window comments only — no tax/compliance retention |
| migrations | all 43 files | no tax/jurisdiction/invoice table |
| permissions | `app/Common/Authorization/Permissions.php` | no `tax.*` constant |
| SSOT | §5 (line 321), §9 row "Financial, Escrow & Tax Guard" (line 668), §11 OPS-002 note (line 709 "encryption of ... creator tax profile"), §12 row 17 (line 742) | TAX-001 |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owning module | Why it is / is NOT the domain |
|---|---|---|---|
| `tax_minor` / `fee_minor` columns, default 0 | `2026-12-18-060000_CreateCheckoutSessions.php:83-94`; `2026-12-18-070000_CreateOrderTables.php:91-97` | Checkout / Order | Inert snapshot slots; no calculation, no rate, no jurisdiction — extension point only |
| `CheckoutRules::TAX_MINOR_DEFAULT = 0` | `modules/Checkout/Config/CheckoutRules.php:57`; consumed `InitiateCheckout.php:116-117`, `ConfirmCheckout.php:248-249,484` | Checkout | Constant zero; the CSV calls it "a DEC-010 TBD marker"; not a Tax engine |
| Ledger settlement with fee/commission snapshot | `RecordOrderSettlement.php`; `commission_config_snapshot` (`2026-12-18-110000_CreateFinanceTables.php:168`) | Finance | Creator commission math; no tax liability split, no `tax:` account |
| Withholding/KYC placeholders | `FinanceRules.php:10,45-49` | Finance | Constant-zero TBDs; payout gating policy, not tax compliance |
| Analytics retention prune | `app/Config/Tasks.php:72` | Analytics | One-off data-hygiene cron; no compliance retention regime |

SSOT control table:

| Control | Status | Evidence |
|---|---|---|
| TAX-001 (VAT/GST/PPN computed and locked into `order_totals` at checkout; recorded separately in the ledger, not mixed with creator royalty) | ABSENT | tax constant 0, never computed; ledger kinds have no tax liability entry; no `tax:{currency}` account (`LedgerAccount.php:41-58` supports platform/creator only) |
| SSOT §12 row 17 gate ("Snapshot pajak terkunci saat checkout + pemisahan liabilitas pajak di ledger") | ABSENT | same |
| SSOT §11 OPS-002 encryption applicability to "creator tax profile" (line 709) | ABSENT (substrate exists) | `encryption.key` posture guard exists (`app/Common/Boot/ProductionPostureGuard.php`), but no creator tax profile data exists to encrypt |
| Master inventory row 17 itemization (jurisdiction/rule ports, tax profiles, invoices, W-8/W-9 workflow) | ABSENT | all zero-hit searches above |

## 4. Proposed bounded responsibilities and non-responsibilities

- Responsibilities (PROPOSED): jurisdiction registry; versioned rate/effective-date snapshots; checkout tax calculation + immutable snapshot into order totals; tax invoice records; tax liability ledger mapping (via Finance); creator tax documentation (W-8/W-9) intake/storage (encrypted per OPS-002 posture); audit/retention of tax records.
- Non-responsibilities (PROPOSED): commission/fee math (Finance), order totals aggregation (Order/Checkout), filing or legal judgment (PRD §4.3 excludes automated legal judgement, line 259), KYC identity verification (Creator/Finance, `DEC-014`).

## 5. Dependencies and allowed direction

PROPOSED: Tax → shared kernel (Money, Clock, AuditWriter, Outbox); Checkout → Tax (calculate-at-confirm read/command contract); Tax → Finance (liability booking through Finance's ledger seam, never direct table writes); Creator → Tax (tax-profile data via contract). Order/Payment never call Tax directly; totals snapshot flows through checkout.

## 6. Candidate aggregates / entities / state machines

- `TaxJurisdiction` (country/region, ruleset ref), `TaxRateSnapshot` (immutable, effective_from/until, version), `OrderTaxSnapshot` (frozen at confirm inside the checkout transaction), `TaxInvoice` (sequential, order-linked), `CreatorTaxProfile` (encrypted doc refs, status: `none|pending|verified`).
- No SSOT-specified state machine for tax; the only related machine is Finance payout (SSOT §6, not tax). PROPOSED lifecycle: rate snapshot `draft → effective → superseded`.

## 7. Candidate commands / queries / events / contracts

- Commands: `UpsertJurisdiction`, `IngestRateSnapshot`, `ComputeCheckoutTax`, `IssueTaxInvoice`, `SubmitCreatorTaxDoc`.
- Queries: `ResolveRate(jurisdiction, at)`, `GetInvoiceByOrder`.
- Events (PROPOSED): `TaxSnapshotRecorded`, `TaxInvoiceIssued` — via `OutboxInterface::append` (owned by Notification's `outbox_events`). Existing frozen money events whose payloads must stay untouched: `OrderPaid` (`currency`, `total_minor` — `modules/Order/Domain/Events/OrderPaid.php:20-23`), `PaymentSucceeded`, `RefundProcessed`; SSOT §5 line 371 shows the intended outbox fan-out ("Tax Invoice + Events") — none of that exists yet.

## 8. Persistence ownership, migrations, constraints

- PROPOSED: `tax_jurisdictions`, `tax_rate_snapshots` (UNIQUE(jurisdiction_id, effective_from), append-only), `tax_invoices` (UNIQUE(order_id), sequential number), `creator_tax_profiles` (UNIQUE(creator_id), encrypted doc refs via `encryption.key` posture). Liability ledger entries must be Finance-owned rows using an EXTENDED `kind`/account-key vocabulary — a Finance-schema change requiring the Schema Contract Matrix, not a Tax-owned ledger.
- Existing tables that must NOT be duplicated: `checkout_sessions` (`tax_minor` lives here), `orders`/`order_items` (totals), `ledger_accounts`/`ledger_entries`/`ledger_transactions` (Finance; `account_key` UNIQUE and `source_key` UNIQUE per `2026-12-23-090000_AddFinanceIdempotencyAnchors.php`), `audit_logs` (`2026-12-18-150000_CreateAuditLogs.php`), `settings` (no tax keys exist in `SettingsCatalog.php`).

## 9. Authorization, scope, abuse controls, audit, retention

- `app/Common/Authorization/Permissions.php`: no tax constants. PROPOSED: `admin.tax.manage` (rates/jurisdictions), `finance.taxdocs.manage` (creator doc review) — NEW.
- Audit: `AuditWriterInterface::record` (`app/Common/Contracts/AuditWriterInterface.php:27-32`, impl `modules/Admin/Infrastructure/Audit/DatabaseAuditWriter.php`) for rate changes, invoice issuance, doc decisions — NEW usage; the writer's PII rules (interface docblock line 23) bind what may be stored.
- Abuse controls (PROPOSED): fail-closed when no effective rate exists for a jurisdiction (WO §5.1 "No silent fallback for ... tax"); tax-id format validation per jurisdiction; rate-input authorization.
- Retention: NO compliance retention regime exists in code (only `retention:prune-analytics`); tax-record retention is a NEW, owner-legal-policy obligation (master inventory row 17 owner gap).

## 10. User-facing / admin workflows and failure states

Buyer: billing country/tax-id at checkout (SSOT §5 line 341 `ConfirmCheckout (Billing Country / Tax ID)` — the hook is named in the sequence but no input field or command parameter exists in `ConfirmCheckout.php`) → tax locked into totals → invoice issued on paid. Admin: manage jurisdictions/rates (effective-dated). Creator: submit W-8/W-9-style docs (encrypted). Failure states (PROPOSED): unknown jurisdiction → fail-closed 422; expired rate → reject; invoice generation failure after payment → compensating outbox retry; doc upload virus-scan via Asset before storage.

## 11. Business decisions needed

| Policy | DEC reference |
|---|---|
| Tax share placeholder | currently marked against `DEC-008` in the checkout migration comment (`2026-12-18-060000_CreateCheckoutSessions.php:90`) — DEC-008 is the currency decision the zero-tax default hangs on |
| Operating jurisdictions/nexus, VAT/GST/PPN treatment, invoice requirements, W-8/W-9 applicability, retention & compliance ownership | recorded unnumbered as "Tax policy" in master inventory §5 + register CSV row D17 ("qualified tax/legal review") — PROPOSED `DEC-026` (tax jurisdictions, rates & invoicing policy) and PROPOSED `DEC-027` (creator tax documentation & retention) |
| Withholding on payouts | `FinanceRules.php:45-49` TBD constant intersects `DEC-011` (payout policy) |

## 12. MVP / post-MVP recommendation

Recorded CONFLICT first: SSOT §11/§12 declares Tax/Compliance module 17 mandatory with the `CI-GATE-001` release gate (and §11 smoke 4 requires "kunci FX & kalkulasi pajak" in the money-path smoke), while `docs/PRD-v2.2.md` §4.1/§4.2 contain NO tax item, §4.3 line 261 excludes payments/payouts for legally unvalidated countries, and no ADR exists; register CSV row D17 records `OWNER_DECISION_REQUIRED`. Recommendation (PROPOSED): owner decision first with qualified tax/legal review — legal/tax rates and filing obligations must never be inferred (WO §4.1; master inventory row 17 "never infer legal rates or filing obligations"). Until decided, the zero-tax constant posture stays as-is because it is explicit, not a silent default. `owner approval status: NOT GRANTED`.

## 13. Test strategy

Unit: rate resolution by effective date, rounding with `Money` minor units, tax-id validators per approved jurisdiction. DB integration: `tax_rate_snapshots` immutability/UNIQUE, invoice UNIQUE(order_id), migration parity + `MigrationsGateCommand`. Cross-module: checkout confirm locks tax into order totals; paid order books a separate tax-liability ledger entry (debit/credit balance per SSOT §10 item 1); refund reverses liability. Concurrency: rate supersede vs checkout confirm race. Security: authz on rate admin, tax-doc encryption at rest (OPS-002 posture), PII rules of the audit writer. Browser smoke: SSOT §11 smoke 4 tax leg once a rate policy exists.

## 14. DO NOT IMPLEMENT

- Do NOT invent VAT/GST/PPN rates, jurisdictions, nexus, invoice numbering law, or filing obligations (unapproved legal policy; WO §4.1 and master inventory row 17 forbid inference).
- Do NOT un-pin `CheckoutRules::TAX_MINOR_DEFAULT`/`WITHHOLDING_SECONDS` without an owner decision (they are recorded TBD markers).
- Do NOT write tax liability rows directly into Finance tables or add a second ledger (Finance owns `ledger_*`; extension requires Finance-owned schema change).
- Do NOT store creator tax documents unencrypted or outside the `encryption.key` posture (SSOT §11 line 709).
- Do NOT delete tax records under the analytics retention cron (`retention:prune-analytics` is Analytics-owned).

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — TAX-001 is fully ABSENT (zero-rate placeholder columns only, no tax ledger kind, no invoice/jurisdiction/withholding code), every substantive rule is legal policy that no code may decide, and the SSOT mandate conflicts with an absent PRD scope record, so the domain stays blocked on owner-approved tax/legal policy.

Sources: all findings above are first-hand reads of the tree at `88d0ffd` — key files: `docs/plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md` (§4.1/§4.2), `docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md` (§2, §4-§6, §11, §12), `docs/PRD-v2.2.md` (§4.1-§4.3, §6.10, §8.2, decision table lines 1579-1598), `docs/audit/MODULE-28-MASTER-INVENTORY.md` (§1, §2, §5), `docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv` (rows D05/D06/D09/D12/D17), `docs/ADR/ADR-0019-coupon-promotion-mkt.md`, `app/Common/Authorization/Permissions.php`, `app/Common/Contracts/{AuditWriterInterface,OutboxInterface}.php`, `app/Common/Money/{Money,SupportedCurrencies}.php`, and the 43 module migrations cited inline.
