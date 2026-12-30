# Domain Discovery — Marketing (register row D12)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 12) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

> **Normalization note (recorded, not the agent's text):** the discovery pass classified this domain `POST_MVP` on the strength of PRD §4.2 + ADR-0019. The SSOT §11/§12 mandates the module. Two owner records conflict, so the classification line is `OWNER_DECISION_REQUIRED` with both citations (the register's rule, Lesson 21); the recommendation section keeps the pass's reasoning verbatim.

## 1. Executive finding

At audited SHA 88d0ffd there is no Marketing domain: `modules/Marketing` does not exist, and genuine code hits for `utm_source|utm_medium|utm_campaign|\butm\b` (excluding the `inputmode` substring false positive), `lead capture`, and `consent` are ZERO. The only campaign/referral/affiliate mentions in code are the scope-exclusion docblock at `modules/Promotion/Config/PromotionRules.php:17-19` ("Campaign landing pages, abandoned-cart notifications and referral/affiliate tracking stay post-MVP... not approved"), backed by ACCEPTED ADR-0019. The commission machinery that MKT-005 would need already exists and is Finance-owned (`commission_rules` table shipping EMPTY per DEC-010, `modules/Finance/Database/Migrations/2026-12-18-110000_CreateFinanceTables.php:15-16,48,91`; `FinanceRules::DEFAULT_COMMISSION_BPS = 0`; `platformFeePercent` setting at `modules/Settings/Config/SettingsCatalog.php:63-64`) — a Marketing build must not duplicate it (master inventory row 12: "do not duplicate Promotion coupon logic"; Wave B §303-305 corrected an earlier claim: there is zero genuine UTM/affiliate surface). MKT-004/005 (SSOT §2 line 119) are both ABSENT.

## 2. Evidence searched

| Search / artifact | Pattern or path | Hits |
|---|---|---|
| grep code | `utm_source\|utm_medium\|utm_campaign\|\butm\b` in `app/ modules/ tests/ .github/ docs/` minus `inputmode` false positives | 0 in code; docs-only hits (master inventory §1/§2 row 12, `WAVE-B-P0-DOMAIN-GAP-DISCOVERY.md:180,209,303-305`) |
| grep code | `campaign\|referral\|affiliate` | 3 lines, all `modules/Promotion/Config/PromotionRules.php:17-19` scope docblock |
| grep code | `attribution` | 2, both payout-basis prose: `modules/Checkout/Infrastructure/Repositories/CheckoutProductProjection.php:49`, `modules/Order/Database/Migrations/2026-12-18-070000_CreateOrderTables.php:179` ("Creator identity snapshot (payout attribution basis)") |
| grep code | `lead_capture\|lead capture\|consent` | 0 |
| adjacent: coupon core | `modules/Promotion` migration + tables | `coupons` (line 118), `coupon_redemptions` (line 176) in `2026-12-21-164000_CreatePromotionTables.php`; checkout `coupon_code` column `2026-12-21-164500_AddCouponCodeToCheckoutSessions.php:11-27`; order `coupon_snapshot` `2026-12-21-165000_AddCouponSnapshotToOrders.php` |
| adjacent: commission engine | `commission` in Finance | `CommissionRule` entity/repo/model, `RecordOrderSettlement.php`, ledger `commission_config_snapshot` (`2026-12-18-110000_CreateFinanceTables.php:168`) |
| adjacent: analytics | `analytics_events` table | `2026-12-18-130000_CreateAnalyticsTables.php:46,82-88` (event_name/occurred_at/actor_id keys) |
| permissions | `app/Common/Authorization/Permissions.php` | only `promotions.coupons.manage` (line 47); no `marketing.*` |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owning module | Why it is / is NOT the domain |
|---|---|---|---|
| Coupon core (codes, limits, redemption ledger, order snapshot) | `modules/Promotion` + `PromotionRules.php` (ADR-0019 ACCEPTED) | Promotion | Discount mechanics only — explicitly NOT campaigns/affiliate (ADR-0019 decision 1) |
| Commission rules + settlement + refund adjustment | `modules/Finance` (`DatabaseCommissionRuleRepository.php`, `RecordOrderSettlement.php`, `RecordRefundAdjustment.php`, ledger `kind` values `order_settlement\|refund_adjustment\|payout\|reversal\|adjustment` at migration lines 159-162) | Finance | The money engine MKT-005 would call — never a second one (master inventory: "the true gap is the attribution capture... never a second money engine") |
| PII-free event recording | `modules/Analytics` (`analytics_events`, allow-list recorder per SSOT §9 `AnalyticsRecorder`) | Analytics | Could host attribution EVENT storage via contract, but owns no campaign/affiliate aggregate |
| Order-level discount + coupon snapshot | `2026-12-21-165000_AddCouponSnapshotToOrders.php`; `orders.discount_minor` (`2026-12-18-070000_CreateOrderTables.php:85`) | Order/Promotion | Coupon snapshot, not attribution |

SSOT control table:

| Control | Status | Evidence |
|---|---|---|
| MKT-004 (UTM/referral/affiliate tracked, sanitized, stored as PII-free session attributes) | ABSENT | 0 code hits; WAVE-B discovery §209 "THE ATTRIBUTION HALF IS ZERO" |
| MKT-005 (affiliate commission only on `paid`/`completed` orders, auto-voided on refund) | ABSENT | no affiliate dimension anywhere; Finance refund-adjustment lane exists but has no affiliate linkage (`RecordRefundAdjustment.php`) |
| SSOT §12 row 12 gate (PII-free tracking + commission auto-void on refund) | ABSENT | same |

## 4. Proposed bounded responsibilities and non-responsibilities

- Responsibilities (PROPOSED): campaign definitions; click/session attribution capture (UTM/referral/affiliate codes, sanitized, PII-free); affiliate/referral registration and link identity; commission-eligibility facts (attribution → order linkage); consent capture flags; fraud guards; refund-reversal signaling to Finance.
- Non-responsibilities (PROPOSED): coupon mechanics (Promotion, ADR-0019), commission computation and ledger booking (Finance), PII-free analytics event sink (Analytics), abandoned-cart email sending (Notification/Automation).

## 5. Dependencies and allowed direction

PROPOSED: Marketing → shared kernel (AuditWriter, Outbox, authorization); Marketing → Identity (actor id only, no PII); Order/Payment → Marketing is FORBIDDEN; instead Marketing consumes `OrderPaid`/`OrderRefunded` outbox facts and calls Finance read contracts to express eligibility. Finance remains the sole money owner.

## 6. Candidate aggregates / entities / state machines

- `Campaign` (definition, window, consent policy), `AttributionTouch` (PII-free session attribute: code, source, medium, campaign, captured_at), `AffiliateReferral` (code → affiliate identity), `AffiliateCommissionRecord` (eligibility state only; amounts computed by Finance).
- State machine (PROPOSED, mirrors MKT-005 wording): `pending → eligible (order paid/completed) → voided (refund)`.

## 7. Candidate commands / queries / events / contracts

- Commands: `CaptureAttribution`, `RegisterAffiliate`, `VoidCommissionsOnRefund` (Finance-executed, Marketing-signaled).
- Queries: `GetAttributionForOrder`, `ListCampaigns`.
- Events (PROPOSED): `AttributionCaptured`, `AffiliateCommissionEligible`, `AffiliateCommissionVoided` — via `OutboxInterface::append`. Frozen events to consume (not re-emit): `OrderPaid`, `OrderPartiallyRefunded`, `OrderRefunded`, `RefundProcessed` (`modules/Order/Domain/Events/`, `modules/Payment/Domain/Events/`).

## 8. Persistence ownership, migrations, constraints

- PROPOSED: `marketing_campaigns`, `marketing_attributions` (order-ref-scoped, UNIQUE(order_ref, touch_seq), no raw IP/PII columns), `marketing_affiliates` (UNIQUE code), `marketing_commission_records` (UNIQUE(order_item_ref, affiliate_id), FK-free value refs to Order via opaque ids per ADR-0008).
- Existing tables that must NOT be duplicated: `coupons`, `coupon_redemptions` (`2026-12-21-164000_CreatePromotionTables.php`), `commission_rules`, `ledger_transactions`/`ledger_entries` (`2026-12-18-110000_CreateFinanceTables.php`), `analytics_events` (`2026-12-18-130000_CreateAnalyticsTables.php`), `checkout_sessions.coupon_code`.

## 9. Authorization, scope, abuse controls, audit, retention

- `app/Common/Authorization/Permissions.php`: no marketing constants. PROPOSED: `marketing.campaigns.manage`, `marketing.affiliates.manage` — NEW.
- Audit via `AuditWriterInterface` (`app/Common/Contracts/AuditWriterInterface.php:27-32`) for affiliate registration and manual voids — NEW usage.
- Abuse controls (PROPOSED, policy-gated): attribution sanitization (SSOT MKT-004: "disanitasi dan disimpan sebagai atribut sesi bebas PII"), self-referral fraud rules, click flooding guards — none may be invented without owner policy (master inventory row 12 owner gap lists fraud rules).
- Retention: attribution window purge — owner decision.

## 10. User-facing / admin workflows and failure states

Admin: create campaign → affiliate onboarding → link distribution → commission report. Buyer journey: land with UTM/referral code → attribute captured (cookie/session, PII-free) → order placed → commission eligible on paid → voided on refund. Failure states (PROPOSED): duplicate attribution per order rejected; refund re-opens void; consent-missing capture dropped.

## 11. Business decisions needed

| Policy | DEC reference |
|---|---|
| Affiliate model/commission rate, payout linkage | existing `DEC-010` (commission model, line 1588) + `DEC-011` (payout schedule, line 1589); master inventory row 12 cites exactly these |
| Attribution window, referral terms, campaign consent/privacy policy, fraud rules | PROPOSED `DEC-025` (attribution & affiliate program policy) — no existing id |

## 12. MVP / post-MVP recommendation

Recorded CONFLICT first: PRD §4.2 line 242 lists "Coupon, campaign, referral, affiliate" as post-MVP and ADR-0019 (ACCEPTED) explicitly keeps campaign/affiliate post-MVP, while SSOT §11/§12 makes module 12 mandatory under the release gate; register CSV row D12 records this conflict unresolved. Recommendation (PROPOSED): honor the ACCEPTED ADR scope — Marketing stays post-MVP unless the owner affirmatively re-opens it; the prerequisite Finance commission engine already exists with fee=0 posture (DEC-010 TBD), so only the attribution half is genuinely missing. `owner approval status: NOT GRANTED`.

## 13. Test strategy

Unit: attribution sanitizer (PII-free), code normalization, eligibility predicate. DB integration: UNIQUE(order_ref, touch_seq), migration parity. Cross-module: OrderPaid → eligible fact; OrderRefunded → void fact reaching Finance without a second money engine. Concurrency: duplicate attribution/order races. Security: injection via UTM params, PII leak negative tests (no email/IP in `marketing_attributions`). Browser smoke: tagged landing → checkout → admin commission view.

## 14. DO NOT IMPLEMENT

- Do NOT duplicate coupon redemption/validation into a Marketing aggregate (WO §4.1; ADR-0019; Promotion owns `coupons`/`coupon_redemptions`).
- Do NOT build a second commission/money engine (Finance owns `commission_rules`, ledger, refund adjustments).
- Do NOT store raw PII/IP in attribution rows (MKT-004 requires PII-free; policy unapproved).
- Do NOT invent commission rates, attribution windows, consent text, or fraud rules (unapproved policies).
- Do NOT route attribution events into `analytics_events` without an Analytics contract (Analytics owns that table).

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — two owner records conflict: PRD v2.2 §4.2 and the ACCEPTED ADR-0019 keep campaigns/referral/affiliate post-MVP, while the SSOT §11/§12 declares module 12 mandatory with a release gate; MKT-004/005 are ABSENT and the affiliate/attribution policy (DEC-025 PROPOSED) is unapproved, so the horizon is the owner's to reconcile.
