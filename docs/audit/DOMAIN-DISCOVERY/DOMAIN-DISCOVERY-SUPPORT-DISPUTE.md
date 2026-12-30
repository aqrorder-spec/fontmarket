# Domain Discovery — Support / Dispute (register row D20)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 20) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

No Support/Dispute domain exists in the tree. The repository has 18 module roots (`ls modules/` — Admin, Analytics, Asset, Cart, Catalog, Checkout, Creator, Delivery, Engagement, Finance, Identity, License, Notification, Order, Payment, Promotion, Search, Settings); no Support root, no ticket/case table, no SLA/escalation/evidence/assignment code. What exists is the Order module's single terminal `disputed` order status plus its `order.disputed` outbox event, a PayPal webhook lane that records unknown/dispute-adjacent provider events without state change, a License issuance gate that refuses entitlement issuance for `disputed` orders, and one permission label wording. These are exactly the "adjacent primitive" vocabulary the work order §4.1 names as NOT the domain. Audited SHA: **88d0ffd** (88d0ffd9e1ec44a12dd5ff7852bed1f93ef501fc).

## 2. Evidence searched

| Search / artifact | Scope | Result |
|---|---|---|
| `grep -rni "support_ticket\|SupportTicket\|escalat\|\bsla\b" app/ modules/ --include=*.php` | whole code tree | 1 hit — false positive (`Slant` table headers in app/Views/storefront/catalog/detail.php:92,103; app/Views/creator/products/form.php:180,192,227). Zero genuine |
| `grep -rn -i "disput" modules/ --include=*.php` | modules/ | 21 hits, all Order/Payment/License (listed below); zero ticket/case-management code |
| `docs/audit/WAVE-B-P0-DOMAIN-GAP-DISCOVERY.md` §0/§4 | recorded sweep at `e39cff6` | `support_ticket\|SupportTicket\|\bticket` = **ZERO**; `dispute` = Order/Payment/License vocabulary + 1 permission label |
| `find modules app -path "*Migration*"` | 48 migration files | No ticket/case/dispute/SLA/evidence table in any migration |
| `modules/Order/Domain/Events/` | directory listing | 10 events incl. `OrderDisputed.php`; no support-domain events |
| `docs/PRD-v2.2.md` | §4.1 (191), §4.2 (238), §4.3 (252), §5.4 (310), §6.6 (435-448), DEC table (1579-1598) | No Support module in MVP/post-MVP/out-of-scope lists; §5.4 refund/dispute journey is a user journey only; DEC-001..020 only |
| `docs/architecture/...28_modules.md` | §6 (388-438), §12 row 20 (745) | SUP-001 state machine; row 20 controls `SUP-001, SVC-005, PAY-002` |
| `docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv` row D20 | register | `OWNER_DECISION_REQUIRED`, NO_ROOT, "no PRD §4.1/§4.2/§4.3 or ADR scope record" |
| `app/Common/Authorization/Permissions.php` | whole file | 26 constants; no support/dispute/ticket permission |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owner | Why it is NOT the domain |
|---|---|---|---|
| `OrderStatus::DISPUTED = 'disputed'`, terminal (`'disputed' => []`) | modules/Order/Domain/Enums/OrderStatus.php:53,70,77 | Order | A single terminal order-lifecycle enum value; no case object, no assignee, no timeline |
| `MutateOrderStatus::markDisputed(orderId, reason)` — the only dispute transition (`paid -> disputed`, "chargeback; provider-dependent") | modules/Order/Application/Commands/MutateOrderStatus.php:238-260; contract modules/Order/Application/Contracts/OrderStatusMutationInterface.php:61-62 | Order | Operator/dis-provider hook, not a case lifecycle; emits the existing `order.disputed` outbox event then stops |
| `OrderDisputed` event (PAY-007; PRD §8.4), outbox name `order.disputed` | modules/Order/Domain/Events/OrderDisputed.php:11-52 | Order | Event vocabulary only — no consumer builds a support case from it |
| Buyer-facing `disputed` badge | modules/Order/Presentation/Account/OrdersController.php:267 | Order | Display only |
| Provider webhook records unknown kinds "recorded, no state change"; `payment_failed` after verified success recorded only — "chargebacks flow through markDisputed later" | modules/Payment/Infrastructure/Adapters/PayPal/PayPalPaymentGateway.php:881-884; modules/Payment/Application/Commands/ProcessWebhook.php:407-409 | Payment | Provider-event intake, not case management; PayPal's dispute event families (e.g. `CUSTOMER.DISPUTE.*`) are not in the map at all |
| License issuance gate: `refunded/disputed` never issue entitlements | modules/License/Application/Commands/IssueEntitlementsForOrder.php:49-60 | License | A refusal predicate, not resolution/reinstatement logic |
| Permission label "Process refunds/disputes." on `FINANCE_REFUNDS_PROCESS` | app/Config/AuthGroups.php:61 | shared RBAC | Wording only; grants refund processing, not ticket authority |

**SSOT controls (§6 + §12 row 20):**

| Control | Status | Evidence |
|---|---|---|
| SUP-001 ticket state machine (open → investigating → awaiting_user → resolved_refund / closed; agent-assignment lock) | **ABSENT** | No ticket entity/table/state enum anywhere; searches above returned zero. SSOT transcription in §6 below |
| Row 20 gate: "State machine tiket terikat guard refund, pembekuan escrow auto-release, & pencabutan lisensi" | **ABSENT** | No freeze primitive: Wave B §4 "nothing freezes for a dispute" (no escrow exists yet); entitlement revocation on dispute is not implemented (DEC-012 OPEN) |
| SVC-005 (dispute freezes service escrow auto-release) | **ABSENT** | No Services Marketplace root exists (modules/ listing); no `service_contract\|escrow` code (Wave B §0 sweep = ZERO) |
| PAY-002 (chargeback linkage) | **ABSENT as domain behavior** — payment webhook intake exists but auto-marks nothing (ProcessWebhook.php:407-409) |

## 4. Proposed bounded responsibilities and non-responsibilities

Responsibilities (candidate): support case aggregate (ticket lifecycle per SUP-001), actor/ownership scope + assignment, evidence attachment references (to Asset-owned storage via existing adapter contract — not new storage), case communication timeline, SLA clocks, escalation, resolution outcome binding (refund order / entitlement action / escrow freeze request), full audit trail via the existing audit contract.

Non-responsibilities: order status mutation authority (stays in Order; Support only REQUESTS via contract), refund execution (stays Finance `ProcessRefund`/`FINANCE_REFUNDS_PROCESS`), ledger mutation (never outside FIN-001 engine), entitlement issue/revoke mechanics (stays License), payment webhook intake (stays Payment), escrow state machine (Services Marketplace domain).

## 5. Dependencies and allowed direction

- Depends on (read/contract): Order (`OrderStatusMutationInterface` — modules/Order/Application/Contracts/OrderStatusMutationInterface.php), License (entitlement status query), Payment (webhook/provider reference reads), Finance (refund initiation contract), Identity (actor context).
- Direction: Support → Order/Payment/Finance/License via frozen interfaces + outbox events only; nothing may write Order/License/Finance tables directly (work order §5.1; ADR-0012 audit ownership).
- Consumers of Support's own events: none today (PROPOSED future consumer: Services Marketplace auto-release freeze).

## 6. Candidate aggregates / entities / state machines

SSOT §6 transcription (SupportSM, lines 430-437) — verbatim:

```mermaid
state "Support & Dispute Lifecycle (SUP-001)" as SupportSM {
    [*] --> open : Buyer / Creator Ticket
    open --> investigating : Agent Assigned (Lock)
    investigating --> awaiting_user : Request Evidence
    awaiting_user --> investigating : User Reply
    investigating --> resolved_refund : Guarded Refund / Escrow Split
    investigating --> closed : Resolved / Rejected
}
```

- §6 preamble (line 390): every transition only via conditional update (`WHERE status = expected_status`) or `SELECT ... FOR UPDATE` inside a DB transaction — the repo already has this pattern in `Common\State\TransitionGuard` + `InvalidTransitionException` (app/Common/State/) and Order's `assertTransition`.
- Candidate entities: SupportCase (aggregate root), CaseMessage, CaseEvidenceRef, SlaClock; value objects: CaseReason (enum incl. chargeback|license|delivery|other), ResolutionOutcome.

## 7. Candidate commands / queries / events / contracts

- Commands: OpenSupportCase, AssignCase, RequestEvidence, RecordCaseReply, ResolveCaseRefund, CloseCase. Queries: ListCases (agent-scoped), CaseTimeline.
- Events (outbox): `support.case_opened`, `support.case_resolved` (PROPOSED names).
- Must reuse existing frozen contracts/events: `OrderDisputed` / `order.disputed` (modules/Order/Domain/Events/OrderDisputed.php:36) as intake trigger; `OrderStatusMutationInterface::markDisputed` (modules/Order/Application/Contracts/OrderStatusMutationInterface.php:62); `AuditWriterInterface` (app/Common/Contracts/AuditWriterInterface.php:22-28); `OutboxInterface` (app/Common/Contracts/OutboxInterface.php); License issuance gate stays the enforcement point.

## 8. Persistence ownership, migrations, constraints

- PROPOSED tables (new module-owned): `support_cases` (BIGINT PK, UNIQUE case_ref, FK order_id nullable, FK opened_by, status enum per SUP-001, sla_due_at, assigned_to nullable, resolved_at), `support_case_messages` (FK case_id), `support_case_evidence` (FK case_id, storage ref only — no file bytes). Indexes: (status, sla_due_at), (assigned_to, status), (opened_by).
- Must NOT duplicate: `orders` (modules/Order/Database/Migrations/2026-12-18-070000_CreateOrderTables.php — carries `status` incl. `disputed`, line 70), `payment_webhook_events` (modules/Payment/Database/Migrations/2026-12-18-080000_CreatePaymentTables.php:219-260, UNIQUE provider_event_id), `audit_logs` (modules/Admin/Database/Migrations/2026-12-18-150000_CreateAuditLogs.php), `license_entitlements`/`license_snapshots` (modules/License/Database/Migrations/2026-12-18-090000_CreateLicenseSnapshotsEntitlements.php), `finance_ledger_transactions` (modules/Finance/Database/Migrations/2026-12-18-110000_CreateFinanceTables.php).

## 9. Authorization, scope, abuse controls, audit, retention

- Existing permission constants file: app/Common/Authorization/Permissions.php — the closest existing grant is `FINANCE_REFUNDS_PROCESS` (line 44, label "Process refunds/disputes." at app/Config/AuthGroups.php:61). No `support.*` constants exist; NEW constants (e.g. `support.cases.read-own`, `support.cases.assign`, `support.cases.resolve`) would be added there and mirrored in docs/permission-matrix.md — NEW, PROPOSED.
- Audit: all case mutations through `AuditWriterInterface` (app/Common/Contracts/AuditWriterInterface.php; Admin owns `audit_logs`, ADR-0012) — existing.
- Abuse controls: rate limiting on case-creation POST via existing `ratelimit` filter pattern (app/Common/Filter/RateLimitFilter.php:68-105) — NEW wiring, existing mechanism. Actor scoping via `ActorContextFilter` (app/Common/Filter/ActorContextFilter.php) — existing.
- Retention: no support retention policy exists anywhere (searched: no `retention` code outside `retention:prune-analytics`, modules/Analytics/Application/Commands/PruneAnalytics.php) — NEW policy needed.

## 10. User-facing / admin workflows and failure states

Buyer/creator: open case from order detail (capped per order), add replies/evidence, view timeline; failures: case-open refused when order not paid/refund-eligible window closed, SLA breach surfacing. Agent: queue by SLA, assign, request evidence, resolve (refund path gated by `FINANCE_REFUNDS_PROCESS`), close/reject. Failure states: resolution requested while refund in flight (serialize via Finance refund operation identity, ADR-0033), entitlement already revoked (License `ChangeEntitlementStatus` guard), double-resolution race (conditional update per SSOT §6).

## 11. Business decisions needed

| Decision | Existing DEC id | Status |
|---|---|---|
| Refund & entitlement revocation policy (drives `resolved_refund` semantics and License revocation on dispute) | **DEC-012** (docs/PRD-v2.2.md:1590 "Refund & entitlement revocation") | OPEN in register (docs/audit/MODULE-28-MASTER-INVENTORY.md §5) |
| Support roles/authority (who may assign/resolve; maker-checker vs single agent) | none — **DEC-031 PROPOSED** ("Support case authority & roles") | new |
| SLA targets, coverage hours, escalation ladder | none — **DEC-032 PROPOSED** | new |
| Evidence retention period + chargeback evidence policy | none — **DEC-033 PROPOSED** | new |
| Chargeback handling: auto-open a case from provider dispute events vs operator-only | none — **DEC-034 PROPOSED** | new |

## 12. MVP / post-MVP recommendation

**Recorded CONFLICT/absence first:** the SSOT §12 row 20 lists Support/Dispute among the 28 mandatory modules with a release gate (docs/architecture/...28_modules.md:745) and the SSOT §11 smoke checks imply dispute coordination, but docs/PRD-v2.2.md §4.1 (MVP list, lines 191-236) contains NO support/ticket item, §4.2 (lines 238-250) does not list one either, and §4.3 does not exclude it — there is no PRD scope record for this domain (register row D20 records exactly this: "OWNER_DECISION_REQUIRED, no PRD §4.1/§4.2/§4.3 or ADR scope record"). PRD §5.4 requires a refund/dispute journey whose step 2 names "Support/finance" — the actor does not exist as a domain. Recommendation (PROPOSED): the dispute-coordination slice (case lifecycle + guarded-refund binding + revocation linkage) is load-bearing for money correctness (Wave B rates the gap P0 "financial exposure") and should be scoped MVP_REQUIRED once DEC-012 and DEC-031..034 are ratified; SLA/escalation richness can phase later. The owner must reconcile the SSOT-vs-PRD horizon; `owner approval status: NOT GRANTED`.

## 13. Test strategy

- Unit: SUP-001 transition table via `TransitionGuard` (legal/illegal edges, terminal closed).
- DB integration: case + messages + audit row in one transaction; conditional-update resolution (two parallel resolves → one winner).
- Cross-module: `order.disputed` event → case auto-stub (per DEC-034 outcome); resolve-refund → Finance refund contract → License revocation; License issuance still refuses for disputed orders.
- Security: IDOR on case ids (buyer sees only own), permission denials for each new constant, evidence-ref path traversal.
- Concurrency: agent-assign lock (row lock per SSOT §6), refund-race with `ProcessRefund`.
- Browser smoke: buyer opens case from order detail; agent resolves; badge states.

## 14. DO NOT IMPLEMENT

- Do NOT reuse the Order `disputed` terminal status as the case state machine (work order §4.1: "Order dispute event vocabulary is not a Support/Dispute case-management domain").
- Do NOT add a second refund path or write `finance_*`/`orders`/`license_*` tables from a Support module.
- Do NOT auto-mark orders disputed from provider webhooks (ProcessWebhook.php:407-409 records a deliberate no-op; changing this is DEC-034 policy, unapproved).
- Do NOT invent SLA numbers, escalation ladders, retention periods, or chargeback evidence rules (DEC-031..034 unapproved).
- Do NOT build escrow freeze logic inside Support — that belongs to the Services Marketplace escrow design (Wave B §4: "never as a standalone ledger bypass").
- Do NOT store evidence file bytes in support tables — reuse the Asset storage adapter boundary.

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — SSOT §12 row 20 makes Support/Dispute release-gate mandatory, but no PRD §4.1/§4.2/§4.3 or ADR scope record exists for it and the refund/revocation authority (DEC-012) plus support-role policy (DEC-031..034 PROPOSED) are unapproved, so the horizon cannot be selected by the agent.
