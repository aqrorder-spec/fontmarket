# Domain Discovery — Operations (register row D26)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 26) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

No Operations domain root exists; what exists is a mapped set of cross-cutting operational primitives owned by other modules: one literal `healthz` liveness route (no `/health/live`, no `/health/ready`, no DB/S3/clamd probes), a 13-entry scheduler with 23 idempotent spark commands, a working maintenance-mode filter, outbox retry with a terminal `failed` state but NO RBAC-gated replay surface for dead rows, seven owner-side runbooks, a CI migrations gate, and a production boot posture guard. This matches the register's `CROSS_CUTTING_ONLY` disposition for D26: real primitives, no Operations root, and the SSOT's OPS probes/DLQ-replay/heartbeat gaps are all ABSENT. Audited SHA: **88d0ffd**.

## 2. Evidence searched

| Search / artifact | Scope | Result |
|---|---|---|
| `grep -rn -i "health" app/ modules/ --include=*.php` (+ `healthz\|health/ready\|health/live\|readiness\|heartbeat`) | whole tree | Only app/Config/Routes.php:28 `$routes->get('healthz', ... 200 'ok')` (comment: "internal; not public probing surface"); comment-level "readiness" words in Asset/Harness; NO ready probe, NO heartbeat. Zero tests reference `healthz` |
| app/Config/Tasks.php (read in full) | scheduler | 13 scheduled entries (lines 24-72) |
| `ls modules/*/Commands/*.php app/Commands/*.php` | commands | 21 module + 2 app (`HarnessDrillCommand`, `MigrationsGateCommand`) = 23 |
| `grep -rn -i "replay\|dead" modules/Notification app/` | outbox/DLQ | Outbox `failed` terminal after `OUTBOX_MAX_ATTEMPTS` (modules/Notification/Application/OutboxProcessor.php:25-27,117-136); `markFailed` at :124; NO replay command/endpoint for dead outbox rows. Adjacent replay CLIs exist in Finance/Payment (below) |
| `ls app/Filters/ modules/*/Config/Filters.php` + app/Config/Filters.php read | maintenance | `maintenance` alias → `Common\Filter\MaintenanceFilter` (Filters.php:70-72); URI-pattern wiring Filters.php:119-140; filter class app/Common/Filter/MaintenanceFilter.php:34-77; settings key `maintenanceMode` (modules/Settings/Config/SettingsCatalog.php:100-101,167); toggle via `admin/settings` POST (modules/Settings/Config/Routes.php:29-31; SettingsController.php:96,136-144) |
| `ls docs/runbooks/` | runbooks | BACKUP_RESTORE, DEPLOYMENT, INCIDENT_RESPONSE, LOAD_TESTING, LOCAL-INTEGRATION-HARNESS, README, SCHEDULER, WAV-01-HANDOFF (7 substantive docs; headers read) |
| `.github/workflows/` | CI gates | ci.yml:122-137 + schema-contract-matrix.yml:116-131 run `php spark migrations:gate inventory|pre|post` |
| app/Common/Boot/ProductionPostureGuard.php (read, lines 1-60) | boot posture | ERN-6 fail-closed guard: rejects noop scanner/local storage/fake payment under production; ACK env `FONTMARKET_ACK_UNSAFE_POSTURE` for storage/scanner only, never payment (ADR-0027 PAY-004) |
| `grep queue` | queue posture | No app/Config/Queue.php (ls: absent); vendor `queue_jobs`/`queue_jobs_failed` provisioned in gate expected list only (app/Commands/MigrationsGateCommand.php:72); Wave C §3: "ZERO application use" |
| Admin console | modules/Admin/Config/Routes.php:24-28 | GET-only `/admin`, `/admin/audit`, `/admin/users`; DashboardController read-only tiles |
| SSOT | §3 (170, 245 OPS-003), §8.3 (615-654), §9 (664), §11 (707-718), §12 row 26 (751) | OPS-001..005 |
| Wave C §3; Register CSV row D26 | prior | primitives mapped first-hand at e58ad96; gaps named |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owner | Why it is NOT the Operations domain |
|---|---|---|---|
| `healthz` literal 200 'ok' | app/Config/Routes.php:26-28 | app | Liveness literal only; OPS-ready checks (DB/S3/clamd/outbox latency/scheduler heartbeat) ABSENT |
| 13-entry scheduler + 23 idempotent commands | app/Config/Tasks.php; commands listing above | per-module | System jobs exist; no scheduler heartbeat record, no Operations-owned job inventory surface |
| Maintenance mode: settings key + filter + admin toggle + maintenance view; settings-read failure degrades to OFF (logged) | app/Common/Filter/MaintenanceFilter.php:34-77; app/Config/Filters.php:119-140; SettingsCatalog.php:100-101 | Settings + shared kernel | Covers shopping surfaces only; SSOT §8.3 wants drain semantics + explicit carve-outs for payment webhooks and (future) license verification — webhook carve-out holds today only incidentally (`webhooks/*` not in the pattern list); no drain/queue-quiesce concept |
| Outbox retry/backoff/terminal-failed | modules/Notification/Application/OutboxProcessor.php:117-136 | Notification | DLQ data exists (`failed` rows) but inspection/replay-with-RBAC UI/command ABSENT |
| Adjacent operator replay CLIs (finance:replay-settlement — docblock: "no authorization gate applies"; payment:retry-refund / resolve-refund / reconcile-refunds — operator-gated per FIN-CP02/F06) | modules/Finance/Commands/ReplaySettlementCommand.php:8-30; modules/Payment/Commands/{RetryRefundCommand.php:46, ReconcileRefundsCommand.php:21,50, ResolveRefundCommand.php} | Finance/Payment | Domain-specific repair tools; not a general DLQ console, no unified RBAC gate, no Operations UI |
| Asset cleanup ledger terminal `dead` state | modules/Asset/Commands/AssetCleanupOrphansCommand.php:13,37-47 | Asset | Asset-internal retry ledger; alert-only reconciliation, no cross-domain DLQ |
| Production boot posture guard | app/Common/Boot/ProductionPostureGuard.php:27-60 | shared kernel | Implements the SSOT §9 row (line 664, OPS-001/OPS-002/PAY-004/STR-001 behavior) — a real OPS-aligned control living in the shared kernel, not an Operations root |
| Audit viewer + dashboard | modules/Admin/Presentation/Admin/{AuditController,DashboardController,UsersController}.php; Routes.php:24-28 | Admin | Read-only monitoring; no ops toggles, no DLQ replay, no metrics |
| Runbooks + CI gates + BACKUP_RESTORE | docs/runbooks/*; .github/workflows | docs/CI | The work order's own warning: "Existing runbooks alone do not prove an Operations domain root" |

**SSOT controls (§3, §8.3, §9, §11, §12 row 26):** the SSOT never spells out five per-id definitions; observed id occurrences: OPS-003 = atomic conditional claim/worker claim (§3 lines 170, 245; diagram line 643); OPS-001/OPS-002 = boot & environment posture incl. `encryption.key` validation (§9 line 664; §11 line 707); OPS-001..005 collectively = health probes, schedulers, DLQ replay, maintenance mode (§8.3 heading line 615; §12 row 26 line 751).

| Control (as observable) | Status | Evidence |
|---|---|---|
| OPS-001 boot/environment posture guard | **IMPLEMENTED (cross-cutting, shared-kernel owned)** | app/Common/Boot/ProductionPostureGuard.php:27-60; wired at both entry points per its docblock (Events.php web + spark) |
| OPS-002 `encryption.key` posture validation | **PARTIAL** | The guard validates posture incl. encryption key per §9 line 664 text (guard covers payment/scanner/storage/HTTPS); per-credential vault usage does not exist (see Integration Hub INT-001 ABSENT). Creator payout-profile encryption exists per Inventory row 7 but was not opened in this sweep — not claimed either way |
| OPS-003 atomic claims on worker/cron jobs | **IMPLEMENTED (per-domain, not unified)** | Outbox claim-with-lease (OutboxEventRepositoryInterface.php:26-65 docblock + OutboxProcessor.php:85-90); Finance payout atomic claim (Inventory §2 row 16; modules/Finance payout machine); Asset upload session claim (SSOT §3 STR-002/OPS-003; Asset commands); no shared claim framework or heartbeat |
| Health & readiness probes `/health/live`, `/health/ready` (MySQL, S3/MinIO, clamd, outbox latency, connector status, scheduler heartbeat) | **ABSENT** | Only `healthz` literal (Routes.php:28); no ready probe; §11 smoke #7 (line 718) requires `GET /health/ready` 200 — unmet |
| DLQ management with RBAC safe replay (outbox, automation, integration webhook dead letters) | **ABSENT** (PARTIAL data layer) | `failed` outbox rows exist with last_error; no replay surface with permission checks; adjacent CLIs are domain-scoped (ReplaySettlementCommand.php:26-30 explicitly ungated) |
| Maintenance mode & graceful drain (banner without breaking payment webhooks / license verify / emergency ops paths) | **PARTIAL** | MaintenanceFilter covers shopping surfaces (Filters.php:119-140); webhook carve-out incidental; drain/quiesce ABSENT |

## 4. Proposed bounded responsibilities and non-responsibilities

Responsibilities (candidate): readiness/liveness probes incl. scheduler heartbeat record, unified dead-letter inventory (outbox `failed`, asset cleanup `dead`, future integration/automation dead rows) with RBAC-gated safe replay, maintenance/drain orchestration on top of the existing settings key, operational metrics/alert emission, runbook-linked incident tooling. Non-responsibilities: audit log ownership (Admin, ADR-0012), outbox mechanics (Notification), domain repair CLIs (Finance/Payment keep their tools; Operations may only orchestrate/invoke), settings catalog (Settings owns the `maintenanceMode` key).

## 5. Dependencies and allowed direction

- Depends on: Notification (outbox status query contract), Asset (cleanup ledger query contract), Settings (maintenance key — already the pattern used by MaintenanceFilter), Admin (audit + permission model), shared kernel (guard, Authorizer).
- Direction: Operations reads domain state via contracts; it never becomes a second owner of `outbox_events` or any domain table; replay actions delegate to the owning module's application commands.

## 6. Candidate aggregates / entities / state machines

- HealthReport (value): per-dependency verdicts (mysql, storage, scanner, outbox-latency, scheduler-heartbeat) — no persistence needed for liveness; heartbeat row PROPOSED (`ops_scheduler_heartbeats`).
- DeadLetterRef (aggregate ref): (queue_name, row_id) resolving to owner module.
- ReplayRequest: `requested → approved(RBAC) → executed | rejected` with audit — PROPOSED state machine.

## 7. Candidate commands / queries / events / contracts

Commands: `ops:health-check`, `ops:dlq-list`, `ops:dlq-replay {queue} {id}` (RBAC-checked), `ops:heartbeat`. Queries: ReadinessQuery, DeadLetterPage. Contracts: reuse `AuditWriterInterface`, `Authorizer` (app/Common/Authorization/Authorizer.php), existing module application commands as the replay executors; reuse the `ratelimit`/`session` filter pair for any ops UI. Events: `ops.alert_raised` (PROPOSED; maps to SSOT "OpsAlert" node, line 605).

## 8. Persistence ownership, migrations, constraints

- PROPOSED tables: `ops_scheduler_heartbeats` (UNIQUE scheduler_name, last_run_at), `ops_replay_requests` (FK target queue/row, requested_by, approved_by, status). Views read existing tables via contracts only.
- Must NOT duplicate: `outbox_events`, `notification_attempts` (Notification-owned), `asset_cleanup_jobs` (modules/Asset/Database/Migrations/2026-12-27-173000_CreateAssetCleanupJobs.php), `audit_logs` (Admin-owned), vendor `queue_jobs`/`queue_jobs_failed` (provisioned, unused — adopt-or-drop is an owner posture decision, Wave C §3).

## 9. Authorization, scope, abuse controls, audit, retention

- Permissions: none ops-specific exist (Permissions.php — none); NEW constants PROPOSED (e.g. `ops.health.read`, `ops.dlq.replay`); SSOT row 26 gate demands "DLQ replay terotorisasi" — currently nothing to authorize.
- Audit: every replay approve/execute through `AuditWriterInterface` — existing; contrast ReplaySettlementCommand's recorded no-gate posture (docblock lines 26-30) which the owner may or may not want replicated.
- Abuse: ops surface session-gated + permission-gated; replay idempotency guaranteed by owner-module commands (e.g. ReplaySettlementCommand.php:15-22 "idempotent by construction").
- Retention: heartbeat/replay-request retention NEW policy (unapproved); BACKUP_RESTORE.md defines owner backup cadence (documentation, owner-executed per PV-10).

## 10. User-facing / admin workflows and failure states

Operator: readiness dashboard (green/red per dependency), dead-letter list with error + age, approve+replay with audit, maintenance toggle reuse, incident checklist linking docs/runbooks/INCIDENT_RESPONSE.md. Failure states: probe dependency down → 503 readiness with per-check detail (liveness stays 200), replay target already converged → no-op + audit (the ReplaySettlementCommand precedent), settings store down during maintenance evaluation → mode OFF + logged (MaintenanceFilter.php:62-77, existing), heartbeat stale → probe reports scheduler down.

## 11. Business decisions needed

| Decision | Existing DEC id | Status |
|---|---|---|
| On-call ownership, alert thresholds, incident severity/SLA | none — **DEC-046 PROPOSED** ("Operational ownership & alerting policy"; Wave C ties this to owner PV-10) | new |
| Maintenance windows/drain policy + what stays up (webhooks, future license verify) | none — **DEC-047 PROPOSED** | new |
| Adopt or drop the provisioned vendor queue | none — **DEC-048 PROPOSED** (Wave C §3 flags the honest posture note) | new |
| Backup/restore cadence verification | covered by PV-10 owner verification (Wave C §3 table) + BACKUP_RESTORE.md | recorded, owner-side |
| Queue backend choice | **DEC-017** (PRD line 1595, "Queue backend: Redis / database / RabbitMQ") | OPEN — directly relevant to DLQ design |

## 12. MVP / post-MVP recommendation

**Recorded scope status first:** no PRD §4.1/§4.2/§4.3 record names an Operations module (PRD §4.1 Admin bullet "Order/payment monitoring", line 234, is the closest MVP text, satisfied by the existing Admin dashboard); the SSOT §12 row 26 (line 751) declares Operations release-gate mandatory and §11 smoke #7 (line 718) requires `GET /health/ready` 200 — currently unmet (ABSENT probe). Register row D26 records `OWNER_DECISION_REQUIRED` with `CROSS_CUTTING_ONLY` implementation status and no PRD scope record. Recommendation (PROPOSED): the readiness-probe + DLQ-replay slice is the cheapest SSOT-gate-critical work (the atomic-claim and maintenance primitives already exist and stay where they are); it should be MVP-scoped IF the owner reconciles the SSOT gate as binding, with metrics/alerting phasing behind DEC-046. Until then OWNER_DECISION_REQUIRED. `owner approval status: NOT GRANTED`.

## 13. Test strategy

- Unit: probe verdict aggregation, heartbeat staleness math, replay-request state machine.
- DB integration: heartbeat write on each scheduled command (or a dedicated ops command), dead-letter inventory reads real `failed` outbox rows, replay through `finance:replay-settlement`-style idempotent executor in a transaction.
- Cross-module: replay of a dead outbox row re-drives email via Notification (fake transport, MOCK-labelled); maintenance filter carve-out matrix (webhook URL reachable while storefront 503).
- Security: ops routes behind session+permission; direct-URL denial for each new permission; replay without `ops.dlq.replay` denied + audited.
- Concurrency: two simultaneous replays of the same dead row → one effect (owner command idempotency + UNIQUE replay request).
- Browser smoke: readiness page, DLQ page, maintenance toggle round-trip.

## 14. DO NOT IMPLEMENT

- Do NOT move `outbox_events`, cleanup ledgers, or audit logs into an Operations module — table ownership is frozen (ADR-0011/0012; Notification/Admin own them).
- Do NOT build a second maintenance switch beside the Settings `maintenanceMode` key — extend orchestration only (MaintenanceFilter + SettingsCatalog are the recorded contract).
- Do NOT strip the authorization gate question from replay tooling — a replay with operator disposition authority must be RBAC-gated (the FIN-CP02/F06 precedent); the ungated `finance:replay-settlement` posture is Finance's recorded design, not a template.
- Do NOT invent alert thresholds, on-call rota, severity levels, or retention windows (DEC-046..048 PROPOSED, unapproved).
- Do NOT adopt or delete the vendor queue tables without the owner posture decision (DEC-048).
- Do NOT fake `healthz` as readiness — a 200 'ok' literal must never be reported as the SSOT `/health/ready` check.

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — the SSOT §11/§12 release gate mandates Operations probes/DLQ-replay that are ABSENT, while no PRD scope record names an Operations module and the operational-ownership policies (DEC-046..048 PROPOSED; PV-10 owner-side) are unapproved; existing primitives are cross-cutting only.
