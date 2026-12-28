# AUDIT Wave B — P0 Shared-Domain Gap Discovery (per-domain, pre-implementation)

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main` · **Audited HEAD:** `a34d23a` (post DOCS-AUDIT-SYNC Phase 1 closure)
**Mandate:** HARN-11-RESIDUAL-REMEDIATION-H11-T06.md §13.10 "Wave B — P0 shared domain and money-path gaps"; plan [docs/plans/2026-12-28-audit-wave-b-p0-domain-gaps.md](../plans/2026-12-28-audit-wave-b-p0-domain-gaps.md). Wave B go received from the user this session ("update memory dan run wave B").
**Code evidence floor:** CI 52302164658 @ `e39cff6` (Tests 2135/9707 + 37 env-gated skips, Security 260/834, MysqlConcurrency 37/2291, migrations:gate 3× PASSED, composer audit 0) — the code tree at `a34d23a` is byte-identical (`git diff --name-only e39cff6 a34d23a` = 5 docs files, all under `docs/**` + `README.md`).
**Baseline docs-lane pair (this session, first-hand):** CI 52304275169 SUCCESS + Docs Audit Sync 52304340436 SUCCESS @ `a34d23a`.
**Method:** read-only discovery per §13.5 — ripgrep-backed keyword, vocabulary and content-level sweeps over `modules/`, `app/`, `app/Common/`, routes, migrations, jobs, events and tests at `a34d23a`; every apparent hit resolved to the exact matching substring (false positive or genuine). **Nature:** discovery + audit + remediation planning only; zero implementation (every lane is owner-decision-gated); zero code/schema/workflow paths changed; PK/FK posture re-verified unchanged (§7).
**Status vocabulary:** as the master inventory (PRESENT / NO MODULE ROOT FOUND — CONFIRMED / PARTIAL CROSS-CUTTING PRIMITIVES / OWNER DECISION REQUIRED). CI evidence is agent-side evidence, never owner/production verification.

## 0. Discovery command record (first-hand at `a34d23a`)

Sweeps (ripgrep-backed; pattern → scope → genuine-code result after false-positive resolution):

| Pattern (case-insensitive where marked) | Scope | Genuine code hits | False positives resolved |
|---|---|---|---|
| `fx_rate\|exchange_rate\|FxRate\|ExchangeRate\|FxSnapshot` | whole tree | **ZERO** | 3 docs/audit + plans mentions only |
| `SupportedCurrencies` | whole tree | 19 code files (the currency allowlist + its consumers) | — |
| `OperatingMode\|CapabilityRegistry\|MarketplaceConfiguration\|MULTI_VENDOR\|SINGLE_VENDOR\|operating_mode` | whole tree | **ZERO** | 7 docs + the docs-audit-sync test registry |
| `gig\|service_contract\|milestone\|escrow` (i) | whole tree | **ZERO** | "the FINAL **milestone**" comments in the Asset S3-M10/M15 test files; `gIg` substring inside `assertStringNotContainsStringIgnoringCase` (TemplatePreviewSandboxTest) |
| `dispute` (i) | whole tree | Order/Payment/License vocabulary + 1 permission label | PRD/history docs |
| `support_ticket\|SupportTicket\|\bticket` | whole tree | **ZERO** | — |
| `tax\|vat\b\|ppn\|invoice` (i) | modules/ | **ZERO** (tax) | every hit is the Catalog `Taxonomy*` (categories/tags) prefix |
| `utm\|affiliate\|attribution\|referral` (i) | whole tree (php/html) | **ZERO** | `inputmode`, `payoutMethod/payoutMinor/payoutMin/PayoutMachine`, `outManual`, `WithoutManage`, `gIg`; 2 documentation comments (payout-attribution design notes; the ADR-0019 out-of-scope note) |
| `commission` (i) | modules/ | the Finance FIN-001 engine (see §5) | — |
| `\bseller` (i) | modules/ | **ONE comment** ("the seller is whole by design", RecordOrderSettlement) | no `seller_id`/`SellerProfile`/seller columns anywhere |
| `\blocale\|\bi18n\|translator\|setLocale\|supportedLocales` | whole tree | CI4 `App.php`/`Feature.php` config + Notification template `locale` | — |

## 1. Localization / Multi-Currency & FX snapshot + default-currency boundary (SSOT #6)

```text
Module: Localization / Multi-Currency (FX snapshot, locale resolution, translation catalog)
Target responsibility: locale resolution + fallback, translation catalog, FX provider port, versioned
  fx_rate_snapshots, deterministic rate lock at checkout, rounding + ledger reconciliation.
Repository root / cross-cutting path: NO MODULE ROOT. Cross-cutting: app/Common/Money/{Money,SupportedCurrencies}.php;
  app/Config/App.php + Feature.php (CI4 locale); modules/Settings (defaultCurrency key); Notification template locale column.
Routes and controllers: none domain-specific.
Application commands / queries: none (no FX/locale use case exists).
Domain entities / policies / invariants: Money VO (minor units = major × 100 BOTH currencies, 2 fraction digits max,
  locale-independent decimal parse, never silently truncated); SupportedCurrencies = closed IDR+USD allowlist
  (owner decision 2026-12-22, session 15) with an explicit scope guard: this is the MARKETPLACE supported set, NOT
  a provider capability set; "display conversion is NOT settlement: no exchange-rate source, conversion, or
  settlement policy is invented here; DEC-008 stays TBD" (verbatim scope guard).
Repositories / adapters: none.
Migrations / tables / FK / unique / indexes: NO fx_rate_snapshots table (zero FX persistence). Currency plumbing is
  pervasive: currency columns on Catalog products; Finance commission_rules/ledger_accounts (per
  (owner_type, creator_id, currency) UNIQUE + the platform-singleton-per-currency idempotency anchor), ledger
  transactions/entries, payout requests/transactions/reconciliation items, refund allocations, creator statements;
  Order/Checkout/Payment carry currency on snapshots and attempts.
Tests: SupportedCurrenciesTest, MoneyTest (unit); currency-constrained lanes across Checkout/Payment/Finance suites.
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6 (code-identical tree).
Agent-side findings: (a) FX snapshot persistence = ZERO (fx_rate/exchange_rate/FxRate: zero code hits);
  (b) no conversion path anywhere — every persisted amount is single-currency by construction; (c) the locale
  surface is CI4 supportedLocales=['en','id'] config (English first, Bahasa Indonesia follow-up, negotiateLocale)
  + the Notification template locale column (single-locale MVP, default 'en', migration comment "TBD (PRD
  silent)"); (d) defaultCurrency EXISTS as a settings key (default 'USD', TBD DEC-008, allowlist =
  SupportedCurrencies::ALL) — a code default, never a ratified decision; (e) the SupportedCurrencies scope guard
  already documents the correct boundary (marketplace set ≠ provider capability set — each adapter fail-closes
  its own provider list, e.g. the PayPal adapter).
Owner-side decisions: DEC-008 default currency; supported locale set + fallback policy; FX source/freshness/
  conversion policy; DEC-IDR-PAYMENT-ROUTE (PayPal IDR route) BEFORE enabling any affected order flow.
Production-only gaps: real FX provider verification, locale coverage verification, real IDR/USD settlement behavior.
Risk / severity: P0 — money-path correctness (rate lock, rounding, reconciliation) once multi-currency conversion exists.
Next remediation checkpoint: a Localization domain build plan (locale resolution, translation catalog/fallback,
  FX provider port, versioned fx_rate_snapshots, deterministic checkout rate lock, rounding + ledger
  reconciliation tests) — only after the owner ratifies DEC-008 + the locale set + the FX policy.
Acceptance criteria: the master inventory §2 row 6 agent-side items; every conversion has a versioned snapshot
  basis; ledger reconciles across currencies; no invented rates (guardrail verbatim).
Final status: NO MODULE ROOT FOUND — CONFIRMED; PARTIAL CROSS-CUTTING PRIMITIVES (Money/SupportedCurrencies,
  locale config, currency plumbing).
```

## 2. Tax / Compliance snapshot + ledger liability contract (SSOT #17)

```text
Module: Tax / Compliance
Target responsibility: tax jurisdiction/rule ports, tax profile data, calculation snapshots at checkout, invoice
  records, tax liability ledger mapping, creator tax documentation workflow.
Repository root / cross-cutting path: NO MODULE ROOT. Cross-cutting: none functional — checkout extension points
  (currency/tax snapshot extension points per the master inventory row 13) are design mentions, not code.
Routes and controllers: none. Application commands / queries: none.
Domain entities / policies / invariants: none.
Repositories / adapters: none.
Migrations / tables / FK / unique / indexes: no tax/vat/invoice/jurisdiction table or column anywhere.
Tests: none.
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6 (code-identical tree).
Agent-side findings: (a) tax|vat|ppn|invoice sweep over modules/ resolves to the Catalog Taxonomy* (categories/
  tags) prefix ONLY — zero genuine tax surface; (b) orders/checkout persist NO tax snapshot; (c) the Finance
  ledger has no tax liability mapping (accounts are gross_sales/platform_fee/creator_payable/promotion_expense
  only); (d) the guardrail is already load-bearing: legal rates/filing obligations are never inferred.
Owner-side decisions: operating jurisdictions, registrations/nexus, VAT/GST/PPN treatment, invoice requirements,
  W-8/W-9 applicability, retention + compliance ownership — with qualified tax/legal review.
Production-only gaps: all of it (no implementation exists).
Risk / severity: P0 (legal exposure) but implementation-blocked on owner policy — no agent-side shortcut exists.
Next remediation checkpoint: a Tax domain plan (jurisdiction rule ports + checkout tax snapshot + invoice
  records + liability ledger mapping) only after the owner supplies the tax policy set.
Acceptance criteria: the master inventory §2 row 17 agent-side items; deterministic tests; never inferred rates.
Final status: NO MODULE ROOT FOUND — CONFIRMED (zero cross-cutting tax primitives beyond the checkout design mention).
```

## 3. Services Marketplace escrow / milestone / IP / dispute contracts (SSOT #9)

```text
Module: Services Marketplace
Target responsibility: service gigs, custom briefs/proposals, immutable service_contract_snapshot, milestones,
  revision cap, escrow integration, deliverable-to-Asset flow, IP/license issuance, dispute-safe auto-release.
Repository root / cross-cutting path: NO MODULE ROOT. Cross-cutting candidates checked: Finance (escrow/holds),
  Asset (deliverable flow), License (IP issuance) — none carries service semantics.
Routes and controllers: none. Application commands / queries: none.
Domain entities / policies / invariants: none.
Repositories / adapters: none.
Migrations / tables / FK / unique / indexes: no gig/brief/proposal/milestone/service-contract/escrow table.
Tests: none (the apparent hits are "the FINAL milestone" work-order comments in Asset S3-M10/M15 test files +
  a 'gIg' substring inside assertStringNotContainsStringIgnoringCase — both recorded as false positives).
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6 (code-identical tree).
Agent-side findings: (a) gig|service_contract|milestone|escrow sweep = ZERO genuine code hits; (b) Finance has
  NO escrow/hold state — settlement books immediately on order.paid (creator_payable), payouts are
  claim/lease-gated; nothing freezes for a dispute (see §4); (c) the License module issues font entitlements
  only — no service IP/contract issuance; (d) the checkout/order state machine has no service lifecycle.
Owner-side decisions: service categories, scope/revision/timeline rules, IP assignment/buyout terms, escrow
  release SLA, dispute resolution, cancellation/refund + tax treatment.
Production-only gaps: all of it.
Risk / severity: P0 (money + legal domain blocker) — fully owner-gated.
Next remediation checkpoint: a Services Marketplace domain plan (contracts, milestones, escrow ledger semantics
  extending — never bypassing — the FIN-001 double-entry engine, deliverable-to-Asset flow, IP/license issuance)
  behind the owner policy set.
Acceptance criteria: the master inventory §2 row 9 agent-side items (state machine, concurrency, ledger, e2e
  local tests; dispute opening freezes auto-release).
Final status: NO MODULE ROOT FOUND — CONFIRMED.
```

## 4. Support / Dispute state machine + financial freeze behavior (SSOT #20)

```text
Module: Support / Dispute
Target responsibility: ticket lifecycle, actor/ownership scope, assignment, evidence, SLA timers, dispute state
  machine, escalation, audit trail, contracts to Order/Payment/Services/Finance; dispute opening freezes
  service escrow auto-release.
Repository root / cross-cutting path: NO MODULE ROOT. Cross-cutting dispute vocabulary (precisely mapped):
  Order OrderStatus::DISPUTED + MutateOrderStatus::markDisputed + Domain/Events/OrderDisputed;
  Payment webhook lane; License issuance gate; one AuthGroups permission label.
Routes and controllers: none domain-specific (OrdersController renders a 'disputed' badge only).
Application commands / queries: Order MutateOrderStatus::markDisputed(orderId, reason) — the ONLY dispute
  transition. No ticket/dispute command anywhere.
Domain entities / policies / invariants: OrderStatus::DISPUTED is TERMINAL ('disputed' => [] empty transition
  set); paid -> disputed is the only inbound edge ("chargeback; provider-dependent"); OrderDisputed event
  (PAY-007, PRD §8.4) emitted with reason. Payment: the PayPal event map covers ONLY
  PAYMENT.CAPTURE.COMPLETED/DENIED/DECLINED/REFUNDED -> payment_succeeded/failed/refund_processed; unknown kinds
  ride along "recorded, no state change"; a payment_failed-after-verified webhook is recorded only — "chargebacks
  flow through markDisputed later" (operator/provider-dependent path, NOT an automated provider event lane).
  License: refunded/disputed/partially_refunded deliberately NEVER issue entitlements (DEC-012 TBD);
  EntitlementStatus refund/dispute-driven revocation policy = DEC-012 OPEN.
Repositories / adapters: none domain-specific.
Migrations / tables / FK / unique / indexes: no ticket/dispute/SLA/evidence table; orders.status carries the
  'disputed' enum value.
Tests: OrderStatusTest transition lanes; PaymentMachineTest webhook lanes; License issuance gates.
Permissions: FINANCE_REFUNDS_PROCESS 'Process refunds/disputes.' — the only dispute-adjacent permission.
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6 (code-identical tree).
Agent-side findings: (a) NO ticket lifecycle, NO dispute state machine beyond the single terminal Order status,
  NO SLA/escalation/evidence/assignment; (b) NO financial freeze: a disputed order's ledger state is untouched
  (settlement already booked; no hold/freeze primitive exists to freeze — consistent with §3: there is no escrow
  to freeze); (c) the webhook lane never auto-marks disputes; (d) refund/dispute-driven entitlement revocation is
  DEC-012 (OPEN).
Owner-side decisions: support roles, SLA/coverage, evidence retention, dispute outcomes, chargeback handling,
  refund authority (DEC-012), escalation policy.
Production-only gaps: dispute/chargeback provider drills (PayPal sandbox dispute events), real SLA observability.
Risk / severity: P0 (financial exposure: dispute without freeze/refund-reversal coordination).
Next remediation checkpoint: a Support/Dispute domain plan (ticket lifecycle + dispute state machine + explicit
  contracts to Order/Payment/Finance; the freeze semantics land WITH the escrow design in §3, never as a
  standalone ledger bypass) behind the owner policy set; DEC-012 ratification is the prerequisite.
Acceptance criteria: the master inventory §2 row 20 agent-side items; dispute opening freezes escrow auto-release;
  no ledger mutation outside the FIN-001 engine.
Final status: NO MODULE ROOT FOUND — CONFIRMED; PARTIAL CROSS-CUTTING VOCABULARY (the single Order disputed
  terminal + webhook recording + issuance gate, precisely bounded above).
```

## 5. Marketing commission attribution / refund reversal contract (SSOT #12)

```text
Module: Marketing (attribution/commission) — the Wave B line is "commission attribution/refund reversal contract"
Target responsibility: attribution/session capture, UTM/referral/affiliate tracking, campaign + lead-capture
  contracts, PII-minimized storage, commission eligibility, refund reversal, consent guards.
Repository root / cross-cutting path: NO MODULE ROOT for attribution. The COMMISSION ENGINE EXISTS in Finance
  (FIN-001/002 — see findings). Promotion (ADR-0019) is the coupon core, deliberately separate.
Routes and controllers: Attribution: none. Commission: the Finance/Creator sales surfaces (payout requests).
Application commands / queries: Finance RecordOrderSettlement, RecordRefundAdjustment, RequestPayout,
  ProcessPayout; DatabaseCommissionRuleRepository::activeRuleFor(currency). Attribution: none.
Domain entities / policies / invariants: FIN-001/002 double-entry settlement (subscribed to 'order.paid'):
  per DISTINCT creator — creator account credit gross_sales G, debit platform_fee F; platform account debit
  gross_sales G, credit platform_fee F, credit creator_payable (G−F); ONE ledger_transactions row (kind
  order_settlement, order_id, currency, commission snapshot); idempotent per (order_id, 'order_settlement').
  The F-03 platform-funded coupon leg (ADR-0019): creator basis stays the UNDISCOUNTED item gross ("the seller
  is whole by design") and the platform books promotion_expense D explicitly; reconciliation equation
  (fee=0, the current DEC-010 TBD posture): creator_payable credits (G) − promotion_expense debits (D) ==
  captured total (T). RecordRefundAdjustment reverses settlements on refund (the refund-reversal half of the
  Wave B line — it exists inside Finance, per-refund, idempotent).
Repositories / adapters: DatabaseCommissionRuleRepository (activeRuleFor: currency-specific rows preferred over
  NULL-currency rows — the fallback resolution is coded and tested).
Migrations / tables / FK / unique / indexes: commission_rules (created 2026-12-18-110000; "DEC-010: ships
  EMPTY"; currency NULL = any currency); orders.commission_config_snapshot (JSON, NULL until Checkout fills,
  FIN-001 basis); ledger_transactions carries the commission snapshot breadcrumb.
Config surface: SettingsCatalog platformFeePercent (0..100, NULL = the platform fee is OFF, TBD DEC-010) +
  the Finance rules engine.
Tests: RecordOrderSettlementTest, RecordRefundAdjustmentTest, PayoutMachineTest, the mysql-concurrency
  settlement/refund-allocation/refund/payout/refund-initial-lease matrix + FinancialScaleMeasurementTest.
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6 (MysqlConcurrency 37/2291; code-identical tree).
Agent-side findings: (a) THE COMMISSION CALCULATION HALF EXISTS — the FIN-001 config-driven engine (rules,
  currency-scoped resolution, order-time snapshot, double-entry booking, refund adjustment reversal,
  reconciliation equation) with DEC-010 still TBD (fee=0 posture, rules table ships empty, platformFeePercent
  default NULL = off); (b) THE ATTRIBUTION HALF IS ZERO — utm/affiliate/attribution/referral sweep = ZERO
  genuine code hits (every match is a substring artifact: inputmode/payoutMethod/outManual/WithoutManage;
  plus two documentation comments: the Order migration's "payout attribution basis" note and the ADR-0019
  scope note "Campaign landing pages, abandoned-cart notifications and referral/affiliate tracking stay
  post-MVP (PRD §6.10 broader list; not approved)"); (c) therefore the Wave B line's true gap = attribution
  capture + its commission-eligibility/refund-reversal LINKAGE (who gets credited beyond the item-creator
  basis), NOT the commission math; (d) refund reversal exists today only as the Finance settlement reversal —
  no attribution-side reversal exists because no attribution exists.
Owner-side decisions: DEC-010 commission model (the fee=0 TBD posture is coded honestly); affiliate model/
  commission rate, attribution window, referral terms, consent/privacy policy, fraud rules, payout linkage.
Production-only gaps: none (nothing to verify until the attribution half is designed and built).
Risk / severity: P0 linkage (Marketing-to-Finance commission contract per the master inventory §3) — but the
  risky half (money math) is already the audited FIN-001 engine; the open half is capture + eligibility.
Next remediation checkpoint: a Marketing attribution plan (attribution/session capture, UTM/referral storage,
  campaign contracts, PII-minimization, consent guards, eligibility + refund reversal linkage into the FIN-001
  engine) behind DEC-010 + the attribution policy set; never a second commission engine.
Acceptance criteria: the master inventory §2 row 12 agent-side items; attribution must reuse the Finance
  engine (no duplicate money math); consent + PII minimization lanes.
Final status: attribution = NO MODULE ROOT FOUND — CONFIRMED (Wave A "view form fields only" phrasing
  corrected — see §8); commission engine = PRESENT — CI EVIDENCE (FIN-001/002, DEC-010 TBD posture honest).
```

## 6. Marketplace Operating Mode control plane (MOM — the required-first MOM-00 discovery)

```text
Module: Marketplace Operating Mode (registry/resolver/enforcement/transition preflight)
Target responsibility: one shared marketplace implementation, two registered modes (SINGLE_VENDOR/MULTI_VENDOR),
  code-defined capability registry, centralized resolution, mode/capability authorization invariants, controlled
  transitions with preflight + impact report, cache/event propagation, full regression.
Repository root / cross-cutting path: NO MODULE ROOT. The audited Settings module (14 files) is the settings
  catalog/service — NOT an operating-mode control plane.
Routes and controllers: modules/Settings/Config/Routes.php (generic admin settings CRUD surface only).
Application commands / queries: SettingsService + SettingsAdminQuery (typed catalog reads/writes only).
Domain entities / policies / invariants: SettingDefinition (key/type/default/validation metadata + TBD marker
  per default); InvalidSettingValue/SettingKeyNotFound. NO mode value object, NO capability registry, NO
  dependency validation, NO transition record.
Repositories / adapters: ArraySettingStore (non-persistent test fallback) + VendorSettingStore over the
  codeigniter4/settings package table (vendor migration; NO own migration — module-owned migration count 0).
Migrations / tables / FK / unique / indexes: none owned; the settings table is vendor-owned.
Tests: the Settings module test set (5 test-path files per the Wave A inventory).
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6 (code-identical tree).
Agent-side findings (the MOM-00 map): (a) OperatingMode|CapabilityRegistry|MarketplaceConfiguration|
  MULTI_VENDOR|SINGLE_VENDOR|operating_mode sweep = ZERO code hits; (b) '\bseller' = ONE comment ("the seller
  is whole by design") — no seller_id/SellerProfile/seller columns anywhere (the no-speculative-seller-columns
  guardrail holds trivially); (c) the SettingsCatalog is a closed registry of 7 business keys (siteName,
  platformFeePercent, downloadAttemptLimit, downloadUrlTtlSeconds, activePaymentProviders, maintenanceMode,
  defaultCurrency) — every default carries its TBD marker (DEC-001/006/008/010); maintenanceMode IS a runtime
  gate (storefront maintenance page) but is NOT mode/capability enforcement; (d) single-vendor operation is
  IMPLICIT (the absence of any multi-vendor capability), never registry-driven; (e) service registration,
  cache, outbox and audit integrations for a mode control plane do not exist.
MOM checkpoint posture: MOM-00 (read-only discovery) — the mapping half is CLOSED by this audit; the
  "before creating" half of MOM-00 is satisfied for the current tree. MOM-01..08 remain NOT EVIDENCED
  (registry/resolver/enforcement/transitions/cache-events/regression — the master inventory §4 table is
  unchanged and stays the tracker).
Owner-side decisions: initial active mode; launch-scope seller capabilities + defaults; seller ownership/
  commission/settlement/payout/dispute policy before enabling multi-vendor financial capabilities;
  maker-checker roles for transitions; multi→single disposition policy.
Production-only gaps: all MOM-01..08 surfaces.
Risk / severity: P0 control-plane (the multi-vendor financial capability switch).
Next remediation checkpoint: a MOM implementation plan (mode VO + capability registry + resolver/guard +
  versioned config + transition preflight/maker-checker) behind the owner decision set; additive migrations
  only; no direct operating_mode update as the transition mechanic (guardrail verbatim).
Acceptance criteria: the master inventory §4 MOM-01..08 agent-side rows; both-mode regression; credentialless
  testing; menu visibility never substitutes for domain enforcement.
Final status: NO MODULE ROOT FOUND — CONFIRMED; Settings = PRESENT — PARTIAL (catalog/service plane only,
  the master inventory row 28 disposition stands).
```

## 7. Financial consistency + schema-contract re-run (§13.10 line 7, no production credentials)

**Financial consistency (agent-side surfaces, no credentials):** the mysql-concurrency matrix
(`FinancialScaleMeasurementTest`, `PayoutConcurrencyTest`, `SettlementConcurrencyTest`,
`RefundAllocationConcurrencyTest`, `RefundConcurrencyTest`, `RefundInitialLeaseConcurrencyTest`) and the Finance
conservation lanes inside the Tests suite (double-entry settlement F-03 equation, refund adjustment, idempotency
invariants). Evidence at the code-identical tree: **MysqlConcurrency 37/2291, Tests 2135/9707 + 37 skips,
migrations:gate 3× PASSED, composer audit 0 — CI 52302164658 @ `e39cff6`** (the batch adds docs only; the code
identity is proven by diff, not assumed).

**Schema contract (PK/FK audit posture):** the manifest `scripts/database/schema-contract.json`
(contract_version 4, source_commit `0a0435c`) asserts **41 migration files / 75 expected tables / 64
module-owned tables / 626 columns / 64 primary-key assertions / 61 UNIQUE-index assertions / 98 foreign-key
assertions / 54 required query indexes / `known_gaps: []`**; every migration path carries a pinned blob SHA-1
fingerprint. `MigrationsGateCommand` floors: EXPECTED_TABLES 75 / MIN_FOREIGN_KEYS 72 / MIN_UNIQUE_INDEXES 40.
Zero migration paths changed by this batch → **no PK/FK property changes authored**; the re-run re-verifies the
existing assertion set unchanged. Last path-triggered matrix run: **52169951607 @ `2d9ae3ad` — success**, with
the migration set byte-identical to the audited HEAD (`git diff --name-only 2d9ae3ad..HEAD -- '*Migrations*'
'app/Commands/MigrationsGateCommand.php'` = 0 paths).

**The genuine re-run (executed this batch):** `schema-contract-matrix.yml` dispatched by workflow at the Wave B
batch HEAD after the push — run ID and the three job conclusions (MySQL 8.4 / MariaDB 11.4 / parity) recorded in
the evidence-closure commit that follows this document.

## 8. Wave A phrasing corrections (append-only, the artifacts named)

1. Master inventory §1 discovery note: "`utm|affiliate|attribution|referral` → view form fields only" — the
   content-level sweep this wave shows those view hits were `inputmode="numeric|decimal"` **substring**
   artifacts, not UTM form fields. Corrected statement: **zero genuine UTM/affiliate/attribution/referral surface
   exists** (the Wave B §5 row records the two documentation-comment exceptions).
2. Master inventory §1 discovery note: "the Order domain's `OrderDisputed` event + PayPal dispute-status
   vocabulary inside Payment webhook handling" — the webhook vocabulary map covers ONLY `PAYMENT.CAPTURE.*` →
   succeeded/failed/refund_processed; **no dispute event is mapped** (unknown kinds ride along recorded-only),
   and chargebacks reach the order via the operator-side `markDisputed` transition. The corrected precision is
   recorded in §4 above.
3. No other Wave A claim was invalidated by the deeper sweeps; the ten-domain keyword conclusions all stand
   (confirmed in §0).

## 9. Remediation sequencing (the next-wave pointer — recommended order, not owner approval)

Per the master inventory §3 P0 list, with Wave B discovery now complete: every P0 domain moves to
"plan-ready behind owner decisions" — (1) Localization/FX (DEC-008 + locale set + FX policy), (2) Tax
(tax policy set), (3) Services Marketplace escrow (service policy set), (4) Support/Dispute (DEC-012 + SLA
policy; lands with the escrow freeze semantics), (5) the Marketing attribution link (DEC-010 + attribution
policy — reuses the FIN-001 engine), (6) MOM control plane (initial mode + capability defaults). Wave C
(Integration Hub, Developer/Public API, Operations readiness) and Wave D remain sequenced per §13.10.
Implementation of any of them stays a separate batch class (code-carrying, TDD RED/GREEN, PK/FK audit on every
migration) — never inside an audit wave.

## 10. Closure status

Wave B discovery+audit = **AGENT-SIDE COMPLETE** for all six §13.10 lanes + the financial consistency/schema
re-run lane (the dispatch evidence lands in the closure commit). All findings are documentation; zero
code/schema/workflow paths changed; HARN-01..08 frozen surfaces untouched; no credentials requested or used;
HARN-09 runtime stays **OPEN / owner-blocked** (HARN-10 registry denial — unchanged by this wave); the owner
decision register (DEC-008/010/011/012/013/014, DEC-IDR-PAYMENT-ROUTE + domain policies) remains the gate on
every implementation lane above.

**Re-run evidence (executed 2026-12-28, the closure record):** `schema-contract-matrix.yml` dispatched by
workflow at the Wave B batch HEAD `8a9f768` — **run 52307914192 (workflow_dispatch) — SUCCESS with all three
jobs green: "Contract on PHP 8.4 / MySQL 8.4" (job 161770861571) success · "Contract on PHP 8.4 / MariaDB 11.4"
(job 161770860999) success · "MySQL 8.4 vs MariaDB 11.4 parity" (job 161771525484) success** — the genuine
first-hand re-run of the schema-contract checks at the audit HEAD, no production credentials. The financial
consistency half stands on the code-identity basis recorded above (CI 52302164658 @ `e39cff6`: MysqlConcurrency
37/2291 incl. FinancialScaleMeasurementTest; Tests 2135/9707 + 37 skips; migrations:gate 3× PASSED — the tree
diff `e39cff6..8a9f768` is docs-only, proven). The batch push's own lanes: CI 52307732790 SUCCESS (the docs-only
cheap detector — expensive suites skipped by design) + Docs Audit Sync 52307803530 SUCCESS.
