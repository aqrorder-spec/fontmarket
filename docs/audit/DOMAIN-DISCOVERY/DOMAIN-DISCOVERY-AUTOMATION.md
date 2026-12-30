# Domain Discovery — Automation (register row D24)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 24) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

No Automation domain exists. All 24 `workflow|automation|rule_engine` grep hits are prose comments about unrelated business workflows (payment late-recovery, moderation, payout); there is no rule/workflow table, no trigger/condition/action engine, no JSON DSL evaluator, no `automation_runs` state, and no user-configurable anything. What exists is a fixed scheduler (13 entries in app/Config/Tasks.php), 23 idempotent spark commands, and the Notification module's hardcoded 8-entry event→template MAP. These are cron wiring, not the SSOT's dual-mode Automation engine — the exact distinction work order §4.1 draws ("Existing cron/scheduler commands are not a configurable Automation domain"). Audited SHA: **88d0ffd**.

## 2. Evidence searched

| Search / artifact | Scope | Result |
|---|---|---|
| `grep -rni "workflow\|automation\|rule_engine\|ruleengine" app/ modules/ --include=*.php` | whole tree | 24 hits — ALL prose comments (modules/Payment/Commands/LatePaymentRecoveryCommand.php:12, modules/Finance/Domain/Entities/PayoutRequest.php:11, modules/Catalog/Application/Commands/SubmitProductForReview.php:24, etc.); zero engine code |
| `grep -rni "welcome\|nudge\|onboarding sequence\|review.reminder\|abandoned.cart"` | whole tree | modules/Promotion/Config/PromotionRules.php:18 (comment listing out-of-scope items) and modules/Catalog/Config/Routes.php:36 (comment) only |
| `modules/Checkout/Application/Commands/AbandonCheckout.php:12-20` | read | Buyer-INITIATED checkout abandonment (CHK-004) — explicitly "No outbox event"; not an automation trigger |
| `find app modules -name "*.php" -path "*Commands*"` | scheduler surface | app/Config/Tasks.php (13 scheduled commands, read in full, lines 21-73); 21 module commands + 2 app commands (listed via ls) |
| `modules/Notification/Config/NotificationRules.php:48-56` | MAP | Fixed 8-entry event→template map (`order.created`, `payment.succeeded`, `license.entitlement_granted`, `creator.application_approved`, `catalog.product_submitted_for_review`, `finance.refund_processed`, `finance.payout_requested`, `finance.payout_completed`) — hardcoded, not configurable |
| Migrations | 48 files | No workflows/rules/runs/automation table |
| SSOT | §8.2 (556-613 incl. diagram), §10 rows (691-695), §12 row 24 (749) | AUT-001..004 defined |
| Register CSV row D24; Inventory §2 row 24 | prior | NO_ROOT; "scheduled commands ... cron wiring, not a configurable rule engine"; PRD §4.2 scopes only 'Email marketing automation dan abandoned cart' post-MVP |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owner | Why it is NOT the domain |
|---|---|---|---|
| Scheduler: `outbox:process`, `asset:process-queue` everyMinute; 5 asset hygiene jobs hourly; `cart:cleanup` daily; `order:expire`, `delivery:expire-grants` 5-min; `checkout:expire-sessions` 15-min; `payment:reconcile` hourly; `retention:prune-analytics` daily | app/Config/Tasks.php:24-72 | per-module commands via cron (ADR-0004) | System-owned lifecycle jobs; no trigger whitelist, no conditions, no user-authored actions, no runs table |
| Transactional outbox replay to in-process dispatcher | modules/Notification/Application/OutboxProcessor.php:19,85-86 (ReplayedDomainEvent carrier) | Notification | The event backbone a future engine would consume — itself not an engine |
| Hardcoded email automations (order receipt, payment confirmation, download ready, moderation, refund/payout updates) | modules/Notification/Config/NotificationRules.php:48-56 | Notification | Fixed mapping; no cadence, no conditions, no override/disable mode |
| `payment:late-recovery` "deterministic recovery workflow" | modules/Payment/Commands/LatePaymentRecoveryCommand.php:12 | Payment | A money-recovery state machine — never to be duplicated by an automation rule |
| Vendor queue package tables provisioned, zero use | app/Commands/MigrationsGateCommand.php:72 (`queue_jobs`, `queue_jobs_failed`) | gate inventory | No queue-driven automation exists |

**SSOT controls (§8.2 + §12 row 24):**

| Control | Status | Evidence |
|---|---|---|
| AUT-001 Default Website Workflows (welcome sequence, abandoned-cart T+2h/T+24h, post-purchase license + T+7d review nudge, milestone review/auto-release reminders, creator scan/approval/payout alerts) | **ABSENT** | None of the five named default flows exists; closest fixed behavior is NotificationRules::MAP (no T+delay nudges at all — no scheduler entry sends delayed reminders) |
| AUT-002 Custom workflows: trigger whitelist (domain events from Outbox) | **ABSENT** | No trigger registry; 0 engine hits |
| AUT-003 Condition DSL (JSON AST, no `eval()`/raw SQL) | **ABSENT** | No DSL/evaluator code; no `eval` usage surface found in module code searched |
| AUT-004 Action whitelist + idempotency `(workflow_id, event_id)` unique run + Override/Disable mode vs defaults | **ABSENT** | No actions catalog, no runs table; the only analogous idempotency keys are Payment/Finance anchors (modules/Finance/Database/Migrations/2026-12-23-090000_AddFinanceIdempotencyAnchors.php) — money-domain, not automation |
| Row 24 gate: "Idempotency (workflow_id, event_id), JSON DSL tanpa eval(), SSRF blocklist pada webhook" | **ABSENT** | as above; SSRF blocklist absent everywhere (see Integration Hub report) |

## 4. Proposed bounded responsibilities and non-responsibilities

Responsibilities (candidate): default-workflow catalog (immutable built-ins with enable/disable state), custom workflow definition (trigger/condition/action, declarative JSON), run scheduler with idempotent claims, per-user cooldown/quiet-hours guardrails, run log + audit, override-of-default governance.

Non-responsibilities: email composition/templates (Notification), coupon issuance mechanics (Promotion owns coupon core — the SSOT action `issue_single_use_coupon` would be a CONTRACT call into Promotion, never a second coupon engine), event publication (outbox stays Notification-owned), order/checkout lifecycle jobs (existing Tasks.php entries stay), payment recovery (Payment-owned).

## 5. Dependencies and allowed direction

- Depends on: Notification outbox (event source, via existing replay carrier semantics), Notification (send via existing template pipeline), Promotion (coupon issue contract — NEW reviewed contract if approved), Integration Hub (for `dispatch_signed_webhook`/`trigger_integration_sync` actions — only if that domain is approved), Analytics (funnel facts read-only), Settings (quiet hours config).
- Direction: Automation consumes outbox events; Automation invokes whitelisted actions through module contracts; nothing writes other modules' tables (work order §5.1).

## 6. Candidate aggregates / entities / state machines

- Workflow (aggregate): id, kind (`default|custom`), trigger event name (whitelist), condition AST (JSON), action spec (whitelist), enabled, version.
- AutomationRun (aggregate): UNIQUE (workflow_id, event_id); state machine PROPOSED: `pending → matched | skipped_condition → running → succeeded | failed(retryable) | dead` with bounded backoff (mirror the outbox discipline, OutboxProcessor.php:25-27,117-136).

## 7. Candidate commands / queries / events / contracts

Commands: EnableDefaultWorkflow, DisableDefaultWorkflow, PublishCustomWorkflow, ExecuteAutomationRun (dispatcher, `automation:dispatch` per SSOT §10 line 692), TriggerFromOutboxEvent. Queries: ListRuns, WorkflowHealth. Contracts: must reuse `OutboxInterface`/replayed-event semantics (modules/Notification/Application/ReplayedDomainEvent.php:12-20), `AuditWriterInterface`, Notification template dispatch via its existing service; the 8 existing outbox event names in NotificationRules.php:48-56 are the ONLY proven-published events a trigger whitelist can currently rely on (plus Order's 10 events in modules/Order/Domain/Events/ — the outbox event names verified there).

## 8. Persistence ownership, migrations, constraints

- PROPOSED tables: `automation_workflows` (UNIQUE (kind, key), version, enabled), `automation_runs` (UNIQUE (workflow_id, event_id), status, attempts, next_attempt_at, last_error), `automation_default_overrides` (UNIQUE default_key; enabled flag). Indexes: (status, next_attempt_at), (workflow_id, created_at).
- Must NOT duplicate: `outbox_events`/`notification_attempts` (Notification-owned, 2026-12-18-120000 migration), `promotion_coupons` core (Promotion-owned, modules/Promotion/Database/Migrations/2026-12-21-164000_CreatePromotionTables.php), `payment_late_recoveries` (Payment-owned, 2026-12-24-150000), vendor `queue_jobs*`.

## 9. Authorization, scope, abuse controls, audit, retention

- Permissions: none exist for automation (Permissions.php read — none); NEW constants PROPOSED (e.g. `automation.workflows.manage`); SSOT §8.2 says Custom Workflows are Admin/Creator-configurable — the actor split is unapproved policy.
- Abuse: SSOT-mandated guardrails — per-user cooldown, quiet hours, SSRF blocklist on webhook actions (SSOT diagram "GuardRail", lines 603-612; §10 line 692 idempotent 1x-per-event) — all NEW.
- Audit: publish/enable/disable and every run failure through `AuditWriterInterface` — existing.
- Retention: run-log retention window NEW policy (unapproved); Analytics' 30-day prune precedent exists (`retention:prune-analytics`, Tasks.php:72).

## 10. User-facing / admin workflows and failure states

Admin: default-workflow list with override/disable toggles; custom workflow editor with trigger/condition/action pickers, dry-run preview, publish with maker approval. Creator (if approved): segment-tag/coupon actions only within owned scope. Failure states: unknown trigger event → publish refused; action target unavailable (e.g. Integration Hub absent) → run parked; repeated failure → terminal `dead` + alert; condition evaluation error → skip + audit (never crash the dispatcher).

## 11. Business decisions needed

| Decision | Existing DEC id | Status |
|---|---|---|
| Default workflow catalog + message cadence/quiet hours | none — **DEC-042 PROPOSED** ("Default automation catalog & cadence") | new |
| Permitted custom actions + who may publish (admin-only vs creator) | none — **DEC-043 PROPOSED** | new |
| Marketing consent basis for automated email (welcome/nudge sequences) | none — ties to the unnumbered consent themes in Inventory §5 | fold into **DEC-044 PROPOSED** |
| Abandoned-cart reminder policy itself | PRD §4.2 line 246 lists "Email marketing automation dan abandoned cart" as Post-MVP — a scope record, not a policy | recorded scope |
| Coupon issuance via automation (limits/stacking with Promotion rules) | none — **DEC-045 PROPOSED** | new |

## 12. MVP / post-MVP recommendation

**Recorded CONFLICT first:** docs/PRD-v2.2.md §4.2 line 246 records only "Email marketing automation dan abandoned cart" as Post-MVP (a growth feature), while the SSOT §8.2/§12 row 24 (line 749) specifies a full dual-mode Automation engine (AUT-001..004) as release-gate mandatory, including it in the §11 smoke check #7 (line 718). Register row D24 records the horizon as undecided. Recommendation (PROPOSED): POST_MVP per the PRD's only written record, with the narrow exception that the event backbone (outbox) and the template MAP already exist and stay Notification-owned; building AUT-001..004 without an owner-ratified catalog/consent policy would violate the no-invented-policy rule. Status stays OWNER_DECISION_REQUIRED until the owner reconciles. `owner approval status: NOT GRANTED`.

## 13. Test strategy

- Unit: condition AST evaluator (no eval — assert parser rejects dynamic code), trigger/action whitelist enforcement, cooldown math.
- DB integration: UNIQUE (workflow_id, event_id) run dedupe; retry→dead transition with backoff.
- Cross-module: outbox event → run → Notification send (fake transport, MOCK-labelled) exactly once; coupon action via Promotion contract (idempotent).
- Security: DSL injection negatives, scope/permission denials, SSRF negative on webhook action.
- Concurrency: parallel `automation:dispatch` workers (SSOT §10 line 692 names this exact scenario) — no duplicate runs/emails.
- Browser smoke: admin workflow list + toggle; run log page.

## 14. DO NOT IMPLEMENT

- Do NOT convert app/Config/Tasks.php cron entries into "automation rules" — they are system-owned lifecycle jobs (work order §4.1).
- Do NOT duplicate the coupon engine or the payment recovery workflow inside Automation (Promotion/Payment own them).
- Do NOT add `eval()`, dynamic PHP, or raw SQL condition evaluation — SSOT §8.2 hard prohibition.
- Do NOT invent the default workflow catalog, cadences, quiet hours, or consent basis (DEC-042..045 PROPOSED, unapproved).
- Do NOT let Automation write email templates or send outside Notification's pipeline.
- Do NOT add delayed reminder schedulers (T+2h/T+24h/T+7d) before DEC-042 exists — that is the automation domain itself, unapproved.

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — PRD §4.2 records only email-marketing automation/abandoned cart as Post-MVP while the SSOT §8.2/§12 mandates the full dual-mode engine with a release gate; the default catalog, consent, and action-allowlist policies (DEC-042..045 PROPOSED) have no owner decision.
