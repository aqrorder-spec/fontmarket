# Domain Discovery — Services Marketplace (register row D09)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 09) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

At audited SHA 88d0ffd no Services Marketplace exists in code: zero genuine hits for `gig`, `service_contract`, `brief`, `proposal`, `milestone`, `deliverable`, `escrow` in `app/ modules/ tests/` PHP (the 6 "milestone/deliverable" matches are prose docblocks about S3 work-order milestones and email deliverability, e.g. `tests/integration/Modules/Asset/LocalS3ProofTest.php:21`, `app/Common/Boot/ProductionEmailConfigurationGuard.php:178`). Critically, even the SSOT's assumed substrate is not fully present: Finance has NO `escrow:{currency}` ledger account type in code — only `platform:{currency}` and `creator:{id}:{currency}` (`modules/Finance/Domain/Entities/LedgerAccount.php:15-16,41,58`; migration `2026-12-23-090000_AddFinanceIdempotencyAnchors.php:16-17`). The vocabulary that DOES exist (`OrderStatus::DISPUTED`, `OrderDisputed` event, PayPal chargeback webhook statuses) belongs to the Order state machine and Payment webhook handling and must not be mistaken for a services escrow domain (WO §4.1). Recorded: master inventory §2 row 9 `NO MODULE ROOT FOUND`; register CSV row D09 `OWNER_DECISION_REQUIRED`/`NO_ROOT`.

## 2. Evidence searched

| Search / artifact | Pattern or path | Hits |
|---|---|---|
| grep code | `milestone\|gig\|proposal\|deliverable\|service_contract\|escrow` in `app/ modules/ tests/` (php) | 6 prose docblocks total; 0 implementation; `escrow` = 0; `proposal` = 0; `service_contract` = 0 |
| grep code | `service` in `app/Common/Authorization/Permissions.php` | 0 constants |
| Finance accounts | `account_key` derivation + unique | `LedgerAccount.php:15-16,41,58`; `2026-12-23-090000_AddFinanceIdempotencyAnchors.php:16-17,63-90` — platform/creator only, no escrow |
| dispute vocabulary | `dispute` in modules | `modules/Order/Domain/Events/OrderDisputed.php:23`; `modules/Order/Application/Commands/MutateOrderStatus.php:238-259` (`markDisputed`, paid→disputed, chargeback); `modules/Order/Domain/Enums/OrderStatus.php:53`; `modules/Payment/Application/Commands/ProcessWebhook.php:408` (chargeback comment); `modules/License/Domain/Enums/EntitlementStatus.php` (revoked-on-dispute) — all Order/Payment/License-owned |
| migrations | all 43 files | no service/milestone/contract table |
| routes/tests/scheduler | 18 `modules/*/Config/Routes.php`, `tests/feature/Modules/` (18 dirs), `app/Config/Tasks.php` (13 commands) | no service route/test/task; SSOT §8.3 names a `service:auto-release` cron — ABSENT from `Tasks.php` |
| SSOT | §4 (lines 254-310), §6 ServiceSM (lines 409-419), §12 row 9 (line 734) | controls SVC-001..005 |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owning module | Why it is / is NOT the domain |
|---|---|---|---|
| Digital product order state machine incl. `disputed` | `modules/Order/Domain/Enums/OrderStatus.php:29-56`; `MutateOrderStatus.php:240-259` | Order | Order lifecycle for digital goods; not gig/proposal/milestone escrow |
| `OrderDisputed` outbox event | `modules/Order/Domain/Events/OrderDisputed.php:23` | Order | Order fact vocabulary — WO §4.1 names exactly this as a false positive |
| Chargeback webhook path | `modules/Payment/Application/Commands/ProcessWebhook.php:408` | Payment | Provider status handling, not a dispute case domain |
| Double-entry ledger with unique anchors | `2026-12-23-090000_AddFinanceIdempotencyAnchors.php` (+ `2026-12-18-110000_CreateFinanceTables.php:124,178,286,356`) | Finance | Settlement substrate; no escrow account type — SVC-002's `escrow:CURRENCY` is not implemented |
| Asset upload/scan pipeline | `modules/Asset` (SSOT §3) | Asset | Reusable deliverable scanning substrate (SVC-003 dependency), not the marketplace |
| License/entitlement + IP certificate vocabulary | `modules/License` | License | Potential SVC-004 issuance target; nothing service-specific exists |

SSOT control table:

| Control | Status | Evidence |
|---|---|---|
| SVC-001 (gig/proposal scope locked into `service_contract_snapshot` at checkout) | ABSENT | `service_contract` = 0 hits; no gig/proposal entity |
| SVC-002 (funds held in isolated `escrow:CURRENCY` Finance account until milestone approval/SLA) | ABSENT | `escrow` = 0 hits; `LedgerAccount::deriveAccountKey` supports only platform/creator (`LedgerAccount.php:41-58`) |
| SVC-003 (deliverable via Asset pipeline; preview vs locked master) | ABSENT (substrate present) | Asset pipeline exists (SSOT §3, implemented); no milestone-submission wiring |
| SVC-004 (atomic milestone release with FOR UPDATE, commission/tax split, License issuance, `max_revisions` cap) | ABSENT | no milestone code; no `service:auto-release` task in `app/Config/Tasks.php` |
| SVC-005 (dispute freeze of auto-release; admin full-refund/full-release/split) | ABSENT | no dispute freeze code; `OrderDisputed` is Order-vocabulary only |
| SSOT §6 Service Contract & Milestone state machine (lines 409-419) | ABSENT | transcribed below for reference |

## 4. Proposed bounded responsibilities and non-responsibilities

- Responsibilities (PROPOSED): service gig catalog; buyer briefs; binding proposals; immutable `service_contract_snapshot`; milestones with revision cap; deliverable submission routed through Asset; escrow custody contract (to Finance); atomic release; dispute freeze contract (to Support/Dispute); IP/license issuance contract (to License).
- Non-responsibilities (PROPOSED): digital font sales (Order), ledger accounting mechanics (Finance), file scanning (Asset), dispute case management itself (Support/Dispute domain), payment capture (Payment).

## 5. Dependencies and allowed direction

PROPOSED: ServicesMarketplace → Checkout/Order (order placement), → Finance (escrow deposit/release commands; Finance owns `ledger_*`), → Asset (deliverable upload contract), → License (certificate issuance), → Notification (outbox). Support/Dispute → ServicesMarketplace (freeze). ServicesMarketplace must NOT write Finance tables directly (PRD §8.3; WO §5.1).

## 6. Candidate aggregates / entities / state machines

- `ServiceGig`, `ServiceBrief`, `ServiceProposal`, `ServiceContract` (root, holds the snapshot), `Milestone` (child), `DeliverableSubmission`.
- SSOT §6 ServiceSM, transcribed verbatim from `docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md:409-419`: `[*] → draft_proposal (Brief Submitted); draft_proposal → funded_escrow (Payment Settled (Escrow)); funded_escrow → in_progress (Creator Starts Work); in_progress → submitted_review (Deliverable Ready (ClamAV OK)); submitted_review → revision_requested (Buyer Revision (<= Max)); revision_requested → submitted_review (Resubmit Deliverable); submitted_review → milestone_approved (Buyer Approve / Auto-Release); submitted_review → disputed (Escalate to Support (Freeze Timer)); milestone_approved → contract_completed (All Milestones Released)` — serialization guards `SVC-004` (conditional update / FOR UPDATE).

## 7. Candidate commands / queries / events / contracts

- Commands: `PublishGig`, `SubmitBrief`, `SubmitProposal`, `AcceptProposal`, `SubmitDeliverable`, `RequestRevision`, `ApproveMilestone`, `FreezeForDispute`, `ResolveDisputeSplit`.
- Queries: `ListGigs`, `GetContract(buyer/creator scoped)`.
- Events (PROPOSED names): `ServiceContractFunded`, `MilestoneSubmitted`, `MilestoneApproved`, `ServiceContractCompleted`, `ServiceContractDisputed` — via existing `OutboxInterface::append`; frozen contracts to reuse: `OrderPaid`/`OrderCompleted`/`OrderDisputed` (Order), Finance ledger command seam (`RecordOrderSettlement` pattern, `modules/Finance/Application/Commands/RecordOrderSettlement.php`), Asset ready-asset contract, `LicenseEntitlementGranted` (`modules/License/Domain/Events/LicenseEntitlementGranted.php`).

## 8. Persistence ownership, migrations, constraints

- PROPOSED: `service_gigs`, `service_briefs`, `service_proposals`, `service_contracts` (UNIQUE(order_item_id) if priced as order items), `service_milestones` (UNIQUE(contract_id, seq), `revision_count`, `max_revisions`, `status`), `service_contract_snapshots` (immutable JSON), FKs to orders/order_items/asset_versions/license entities. Any Finance `escrow:{currency}` account-key extension is Finance-owned schema, not a second ledger.
- Existing tables that must NOT be duplicated: `orders`, `order_items`, `order_status_history` (`2026-12-18-070000_CreateOrderTables.php`), `ledger_accounts`, `ledger_entries`, `ledger_transactions`, `payout_requests`, `commission_rules` (`2026-12-18-110000_CreateFinanceTables.php`), `asset_upload_sessions`, `asset_versions` (`2026-12-18-030000_CreateAssetTables.php`), `license_templates`, `license_snapshots`, `license_entitlements` (`2026-12-18-090000/014000`), `download_grants` (`2026-12-18-100000_CreateDeliveryTables.php`).

## 9. Authorization, scope, abuse controls, audit, retention

- `app/Common/Authorization/Permissions.php` has no service constants. PROPOSED: `services.contracts.manage` (creator), `services.contracts.read-own` (buyer/creator), `services.disputes.resolve` (admin) — NEW.
- Audit: `AuditWriterInterface::record` reuse for proposal acceptance, milestone approval, dispute freeze/resolve (NEW usage). Outbox for all cross-module effects.
- Abuse controls (PROPOSED): revision cap enforcement (SVC-004), auto-release SLA timer with atomic claim (scheduler, mirroring `order:expire` pattern in `app/Config/Tasks.php:59`), deliverable scan gate via Asset (SVC-003), buyer-ownership IDOR guards.

## 10. User-facing / admin workflows and failure states

Buyer: pick gig → brief → accept proposal → checkout (escrow funding) → review deliverable → approve/revise/dispute. Creator: publish gig → propose → deliver → payout after release. Failure states (PROPOSED): double approve (409 via conditional update), revision over cap (422), dispute-open freeze blocks auto-release (SVC-005), scan-infected deliverable rejected by Asset (422), escrow release vs dispute race → exactly one wins (SSOT §10 item 3).

## 11. Business decisions needed

| Policy | DEC reference |
|---|---|
| Service categories, scope/revision/timeline rules, IP assignment/buyout terms, escrow release SLA, dispute resolution, cancellation/refund and tax treatment | recorded unnumbered as "Services policy" in master inventory §5 + register CSV row D09 — PROPOSED `DEC-024` (Services Marketplace policy bundle); intersects existing `DEC-010` (commission) and `DEC-012` (refund/revocation) |

## 12. MVP / post-MVP recommendation

Recorded CONFLICT first: SSOT §12 row 9 declares Services Marketplace mandatory under the `CI-GATE-001` release gate, while PRD §4.1/§4.2 contain no services item (§4.3 excludes "Automated legal judgement atas lisensi atau kepemilikan font", line 259) and no ADR exists; register CSV row D09 records `OWNER_DECISION_REQUIRED`. Recommendation (PROPOSED): do not start until DEC-024 (PROPOSED) is decided — the escrow substrate itself (`escrow:{currency}` account type) is missing from Finance, so this is the largest of the five builds and entirely policy-blocked. `owner approval status: NOT GRANTED`.

## 13. Test strategy

Unit: ServiceSM transition guards, revision-cap math, snapshot immutability. DB integration: contract+milestone atomic commit, FOR UPDATE release, migration parity. Cross-module: Payment→escrow deposit, Asset scan gate, License issuance on approval, freeze on dispute. Concurrency: parallel approve vs dispute (SSOT §10 item 3: "dana escrow tidak pernah dirilis ganda maupun bocor"), parallel auto-release vs manual approval. Security: buyer/creator cross-access (IDOR), deliverable malware negative fixtures. Browser smoke: SSOT §11 smoke 5 (contract → escrow → deliverable → approval → master files + IP certificate).

## 14. DO NOT IMPLEMENT

- Do NOT reuse `OrderStatus::DISPUTED`/`OrderDisputed` as the services dispute mechanism (Order-owned vocabulary).
- Do NOT invent `escrow:{currency}` ledger accounting, release SLA, split-settlement ratios, or IP-transfer legal text (unapproved policies; Finance/License own those tables).
- Do NOT implement service orders outside the Order aggregate or a second ledger.
- Do NOT build milestone auto-release timers before the SLA policy exists (no `service:auto-release` may appear in `app/Config/Tasks.php` unapproved).

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — SVC-001..005 are all ABSENT (zero gig/milestone/escrow code, no `escrow:{currency}` Finance account), the only matching vocabulary is Order/Payment dispute primitives that must not be reused, and every material policy (IP terms, SLA, dispute outcomes, tax treatment) is an unrecorded owner decision.
