# AUDIT Wave C — P1 External Platform & Operations Discovery (per-domain, pre-implementation)

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main` · **Audited HEAD:** `e58ad96` (Wave B evidence closure; code tree identical to `e39cff6`, proven by diff)
**Mandate:** §13.10 Wave C; plan [docs/plans/2026-12-28-audit-waves-c-d-loop.md](../plans/2026-12-28-audit-waves-c-d-loop.md). Code evidence floor: CI 52302164658 @ `e39cff6` (Tests 2135/9707 + 37 skips, MysqlConcurrency 37/2291, gates 3× PASSED); baseline docs-lane pair @ `e58ad96`: CI 52308504751 + Docs Audit Sync 52308577217 SUCCESS.
**Method:** read-only §13.5 sweeps at `e58ad96`; every hit resolved to the exact substring; the gate numbers quoted below are extracted first-hand from the code-carrying CI log (tests job 161751581312).
**Status vocabulary:** as the master inventory. CI evidence is agent-side evidence, never owner/production verification.

## 0. Discovery sweep record (first-hand at `e58ad96`)

| Pattern (i = case-insensitive) | Scope | Genuine code hits | False positives resolved |
|---|---|---|---|
| `connector\|IntegrationHub\|integration_hub\|api_key\|ApiKey` | modules/ | **ZERO** | — |
| `'api\|"/api\|/api` | all 19 Routes.php files | **ZERO /api/ segments** | — |
| `throttle\|rate.?limit` (i) | app/Config/Filters, Routes files | Identity auth routes only: `ratelimit:10,60` on register/login/forgot/reset/verify (PRD §14.1) | no public-API quota system |
| `extends BaseCommand` | modules/ + app/ | **23 commands** (21 module + 2 app) | — |
| scheduler | app/Config/Tasks.php | 13 scheduled commands | — |
| `readiness\|liveness\|readyz` | app/, modules/, DEPLOYMENT.md | healthz route only (basic 200 'ok') | comment-level "readiness" words in Asset/Harness docs |
| `service('queue')\|Queue::\|queue:work` | app/, modules/, runbooks | **ZERO application use** | the vendor queue tables are provisioned only (§3) |
| `queue:failed\|failed_jobs\|DLQ` | app/, modules/, runbooks, workflows | **ZERO** (only the gate's expected-table list mentions `queue_jobs_failed`) | — |
| `blog\|article\|editorial\|landing page` (i) | modules/, app/Views | **ZERO genuine** (see Wave D doc) | — |

## 1. Integration Hub (SSOT #21)

```text
Module: Integration Hub
Target responsibility: connector registry, encrypted credential references/vault adapter, inbound HMAC +
  timestamp/replay protection, outbound signed delivery, idempotency, SSRF protection, timeout, retries,
  circuit breaker, audit.
Repository root / cross-cutting path: NO MODULE ROOT. Cross-cutting primitive found: the Payment module's
  inbound provider webhook lane (the ONLY inbound-webhook surface in the repository).
Routes and controllers: modules/Payment webhook route (provider-scoped); no connector/webhook registry routes.
Application commands / queries: Payment ProcessWebhook (+ the PayPal adapter's verifyWebhook).
Domain entities / policies / invariants: the PayPal adapter verifies inbound webhooks via the provider API
  (POST /v1/notifications/verify-webhook-signature — PayPalPaymentGateway::verifyWebhook, line 461); webhook
  events are stored redacted with event uniqueness (payment_webhook_events UNIQUE (provider, provider_event_id));
  unknown event kinds are recorded-only. This is PROVIDER-SCOPED verification, NOT a general inbound HMAC/
  timestamp/replay protection layer for arbitrary connectors.
Repositories / adapters: none beyond Payment's own.
Migrations / tables / FK / unique / indexes: payment_webhook_events only; no connector/credential-reference table.
Tests: the Payment webhook lanes (PaymentMachineTest + feature lanes).
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6.
Agent-side findings: (a) connector/api_key sweep = ZERO; (b) the External Integration Plan
  (docs/audit/EXTERNAL-INTEGRATION-PLAN.md) is DOCUMENTATION, not an implementation (the master inventory
  states this verbatim); (c) the one genuine primitive (provider webhook verification + event uniqueness +
  redaction) is payment-scoped and would be the pattern reference, never the reuse surface, for a future hub;
  (d) no vault adapter, no outbound signed delivery, no circuit breaker, no SSRF guard layer exists anywhere.
Owner-side decisions: allowed providers/connectors, data-sharing purpose, retention/consent, credential
  provisioning/rotation owner, webhook endpoint ownership, vendor contracts.
Production-only gaps: all of it.
Risk / severity: P1 (external platform surface).
Next remediation checkpoint: an Integration Hub domain plan behind the owner policy set; the Payment webhook
  lane's discipline (verify → redact → dedupe → record-only-unknown) is the in-repository precedent.
Acceptance criteria: the master inventory §2 row 21 agent-side items.
Final status: NO MODULE ROOT FOUND — CONFIRMED; PARTIAL CROSS-CUTTING PRIMITIVE (the payment-scoped webhook
  verification lane, precisely bounded).
```

## 2. Developer / Public API (SSOT #22)

```text
Module: Developer / Public API
Target responsibility: versioned API routes, hashed scoped API keys/PAT, OAuth2 only if required,
  quota/rate limit, idempotency, error envelope, audit, license-verification endpoint.
Repository root / cross-cutting path: NO MODULE ROOT. Zero cross-cutting primitives.
Routes and controllers: ZERO /api/ segments across all 19 route files (app/Config/Routes.php + 18 module
  route files) — every public surface is the HTML storefront/creator/admin surface.
Application commands / queries: none.
Domain entities / policies / invariants: none.
Repositories / adapters: none.
Migrations / tables / FK / unique / indexes: no api_key/token/quota table.
Tests: none.
CI workflow + run ID + commit SHA: CI 52302164658 @ e39cff6.
Agent-side findings: (a) the only rate limiting in the repository is the Identity auth-route filter
  (ratelimit:10,60 on register/login/forgot/reset/verify — PRD §14.1 session-13 harness) — an
  authentication-abuse control, NOT a public-API quota system; (b) no API key hashing, no scope catalog,
  no error envelope, no API versioning; (c) the Authentication/Authorization spine (Shield + AuthGroups
  permissions) is the future foundation but nothing API-shaped rides it today.
Owner-side decisions: public API product policy, partner onboarding, scope catalog, quotas, SLA, support/
  security disclosure, developer terms.
Production-only gaps: all of it.
Risk / severity: P1.
Next remediation checkpoint: a Developer/Public API domain plan behind the owner policy set.
Acceptance criteria: the master inventory §2 row 22 agent-side items (scope-escalation + revocation lanes).
Final status: NO MODULE ROOT FOUND — CONFIRMED (zero cross-cutting primitives beyond the auth spine).
```

## 3. Operations readiness (SSOT #26 — the cross-cutting control plane)

The master inventory's "NO MODULE ROOT FOUND (operational primitives cross-cutting)" is confirmed with the primitives now MAPPED first-hand:

| Surface | First-hand inventory at `e58ad96` | Gap vs the §13.10 lane |
|---|---|---|
| Spark commands | **23** (21 module commands across Analytics/Asset/Cart/Checkout/Delivery/Finance/License/Notification/Order/Payment + 2 app: HarnessDrill, MigrationsGate) | no DLQ inspection/replay command; no drain/maintenance command |
| Scheduler (app/Config/Tasks.php, ADR-0004; cron via SCHEDULER.md — owner registers) | **13 entries**: outbox:process + asset:process-queue every minute; asset:purge-sessions / sweep-temp-files / generate-previews / cleanup-orphans / reconcile-object-intents hourly; cart:cleanup daily 03:00; order:expire + delivery:expire-grants every 5 min; checkout:expire-sessions every 15 min; payment:reconcile + retention:prune-analytics hourly | no scheduler heartbeat/health probe |
| Health/readiness | `healthz` route → plain 200 'ok' | **no deep readiness** (no DB/queue/outbox/downstream probe; no readiness-vs-liveness split) |
| Queue | vendor `codeigniter4/queue` tables provisioned (`queue_jobs`, `queue_jobs_failed` in the gate's expected tables) — **ZERO application use of the queue service** (no app/Config/Queue.php; the notification lane uses its own `outbox_events` transactional outbox; the asset pipeline is a DB state queue over upload sessions) | DLQ inspection/replay **with RBAC absent**; the provisioned-but-unused queue is an honest posture note for the owner (either adopt or drop) |
| Maintenance | `maintenanceMode` settings key + the maintenance page gating shopping routes | no drain/safe-maintenance mode |
| Metrics/alerting | **none** | absent (owner PV-10) |
| Runbooks | 7 documents (BACKUP_RESTORE, DEPLOYMENT, INCIDENT_RESPONSE, LOAD_TESTING, SCHEDULER, LOCAL-INTEGRATION-HARNESS, WAV-01-HANDOFF) | **count drift found + remediated in-batch (§4 below)** |
| Backup/restore | BACKUP_RESTORE.md runbook | execution + verification is owner-side (PV-10) |

**§4 — the runbook count drift (found + remediated in-batch):** `docs/runbooks/README.md` and `docs/runbooks/DEPLOYMENT.md` §2.3 carried pre-ASSET-S3 gate numbers ("inventory 31 files / 18 namespaces; post gate 64 tables / 81 FK / 109 unique" — the MKT coupon-batch era). Current first-hand values, extracted from the code-carrying CI log (run 52302164658 @ `e39cff6`, tests job 161751581312): **"Migration inventory: 48 file(s) across 19 namespace(s)" + "Schema: 75 table(s), 102 foreign key(s), 137 unique index(es)"**. Both files refreshed with the supersede note naming the historical values (never silently rewritten). The drift had crossed six ASSET-S3 schema batches unremarked — the runbooks were outside every count-resync surface (the seven-surface resync discipline covers gate/contract/fixtures/inventory/Table/MigrationInventoryTest, not runbook prose). **Lesson filed to MEMORY.**

**Operations disposition:** the operational-primitive inventory the master inventory called for ("Inventory app/Commands, scheduler tasks, health/readiness endpoints, queue and harness before creating a module") is **CLOSED as an inventory**; the named gaps (deep readiness probe, DLQ inspection/replay with RBAC, scheduler heartbeat, metrics/alerting, safe maintenance/drain) remain the §13.10 work items behind the owner's PV-10 + on-call decisions.

## 4. Notification/SMTP + Asset/Delivery live staging evidence (owner-run only — the lane's nature)

This lane is owner-run BY DESIGN: the agent-side evidence is complete and stands (the fake/null transport tests with the explicit MOCK labelling discipline, the TemplatePreviewSandbox lane, the transactional outbox + delivery-attempt audit trail, the Asset/Delivery local S3 proof suite, the HARN harness) — the LIVE staging evidence (real SMTP deliverability/SPF/DKIM/DMARC + bounce/complaint handling; real private S3 + CDN/CORS/browser font loading) is PV-06/PV-04, owner-controlled, unchanged by this wave. No agent-side action exists or is claimed.

## 5. Wave C closure status

All four §13.10 Wave C lanes evidenced: Integration Hub NO ROOT CONFIRMED (one bounded primitive), Developer/Public API NO ROOT CONFIRMED (zero primitives), Operations primitives inventoried first-hand with the named gaps + the runbook drift found-and-remediated in-batch, the owner-run boundary confirmed. Zero code/schema/workflow paths; PK/FK posture unchanged (the Wave B matrix dispatch 52307914192 @ `8a9f768` remains the standing 3/3-green evidence; the migration set is unchanged since — proven by diff). No credentials; HARN-01..08 frozen; HARN-09 runtime stays OPEN/owner-blocked. Every implementation lane above is owner-decision-gated (integration/API policy sets; PV-10 operational ownership).
