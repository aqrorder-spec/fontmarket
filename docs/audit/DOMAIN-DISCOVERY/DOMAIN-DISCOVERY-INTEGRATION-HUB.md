# Domain Discovery — Integration Hub (register row D21)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 21) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

No Integration Hub domain exists. Greps for `connector`, `credential.vault`, `circuit.break`, `ssrf` across `app/ modules/` PHP return **0 hits**; there is no connector registry, no credential vault table, no inbound/outbound generic webhook surface, no delivery log, no per-tenant connector config, and no admin connector controls. What exists is three one-off, provider-scoped adapter lanes — the Payment module's inbound provider webhook (the only inbound webhook in the repo, with real signature verification), the Asset module's S3/ClamAV adapters, and Notification's SMTP seam — plus `docs/audit/EXTERNAL-INTEGRATION-PLAN.md`, which is documentation of owner procedures, not an implementation. These are precisely the adjacent primitives the work order §4.1 warns "do not automatically amount to a general Integration Hub". Audited SHA: **88d0ffd**.

## 2. Evidence searched

| Search / artifact | Scope | Result |
|---|---|---|
| `grep -rni "connector\|credential.vault\|circuit.break\|ssrf" app/ modules/ --include=*.php` | whole tree | **0 hits** |
| `grep -rni "api_key\|apikey" app/ modules/ --include=*.php` | whole tree | **0 hits** |
| `grep -rni "oauth" app/ modules/ --include=*.php` | whole tree | 16 hits — all PayPal adapter (`PayPalOAuthToken.php` client-credentials, ADR-0021) + the Shield `noauth` filter false positives |
| `grep -rn -i "webhook" modules/Payment --include=*.php` | Payment module | 447 lines across ~50 files (controller, ProcessWebhook, repository, migration, tests-facing DTOs) — provider-scoped only |
| Routes: `grep "'api\|connector\|webhook" modules/*/Config/Routes.php app/Config/Routes.php` | 19 route files | Only `webhooks/payments/{provider}` (modules/Payment/Config/Routes.php); no connector/subscription routes |
| Migrations: `find app modules -path "*Migration*"` | 48 files | No connector/credential/webhook-subscription/delivery-log table |
| `docs/audit/EXTERNAL-INTEGRATION-PLAN.md` (233 lines, read in full) | docs | Owner drill procedures for PayPal/S3/ClamAV/currencies; explicitly evidence-tier documentation |
| `docs/audit/WAVE-C-...DISCOVERY.md` §0/§1 | recorded sweep at `e58ad96` | `connector\|IntegrationHub\|integration_hub\|api_key\|ApiKey` = **ZERO** in modules/ |
| `docs/audit/MODULE-28-MASTER-INVENTORY.md` §2 row 21 | inventory | "NO MODULE ROOT FOUND"; "the External Integration Plan is documentation, not an implementation" |
| SSOT | §8.1 (545-554), §9 row (670), §11 (707-710), §12 row 21 (746) | INT-001..003 defined; heading says "INT-001..004, API-001..004" but only INT-001..003/API-001..003 have control text in §8.1 (observed discrepancy) |
| Register CSV row D21 | register | OWNER_DECISION_REQUIRED; recorded CONFLICT (PRD §4.2 post-MVP vs SSOT mandatory) |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owner | Why it is NOT the hub |
|---|---|---|---|
| Inbound provider webhook surface `POST /webhooks/payments/{provider}` — full header map to application service; 401 on bad signature with `signature_valid=0` forensics row; CSRF-exempt via `webhooks/*` | modules/Payment/Presentation/WebhookController.php:58-118; CSRF exemption app/Config/Filters.php:88 | Payment | Provider-scoped (PayPal/fake only); no registry, no per-connector config, no timestamp-tolerance anti-replay window, no subscription model |
| Real signature verification via PayPal `/v1/notifications/verify-webhook-signature` | modules/Payment/Infrastructure/Adapters/PayPal/PayPalPaymentGateway.php:78,461-514 | Payment | The pattern reference for INT-002, never a general HMAC layer |
| Webhook event dedupe `UNIQUE(provider_event_id)` + `signature_valid` column + redaction | modules/Payment/Database/Migrations/2026-12-18-080000_CreatePaymentTables.php:219,241-242,260 | Payment | Intake hygiene, not a hub delivery log |
| PayPal OAuth2 client-credentials token manager | modules/Payment/Infrastructure/Adapters/PayPal/PayPalOAuthToken.php:11-13 | Payment | Gateway auth for one provider; not a credential vault (INT-001 wants encryption via `encryption.key`, never-logged secrets — no such vault exists) |
| Outbound one-off integrations: PayPal REST calls, `S3SigV4Adapter`/`S3SigV4Signer`, `ClamdAssetScanner`, `EmailSenderInterface` SMTP | modules/Payment/Infrastructure/Adapters/PayPal/PayPalPaymentGateway.php; modules/Asset/Infrastructure/Adapters/Storage/S3SigV4Adapter.php; modules/Asset/Infrastructure/Adapters/Scanning/ClamdAssetScanner.php; app/Common/Contracts/EmailSenderInterface.php | Payment / Asset / Notification | Hard-wired seams per ADR-0006/0021/0022/0023; no connector abstraction, no `(connector_id, event_id)` idempotency, no ≤5s timeout policy object, no SSRF blocklist, no circuit breaker |
| EXTERNAL-INTEGRATION-PLAN | docs/audit/EXTERNAL-INTEGRATION-PLAN.md:1-233 | docs | "documentation, not an implementation" (Inventory §2 row 21) |

**SSOT controls (§8.1 + §12 row 21):**

| Control | Status | Evidence |
|---|---|---|
| INT-001 Encrypted Credential Vault (secrets encrypted with `encryption.key` (OPS-002), never logged/returned) | **ABSENT** | 0 vault/connector hits; no credential table; the only secrets handling is env-var based (`asset.s3.*`, `payment.paypal.*` — EXTERNAL-INTEGRATION-PLAN.md §1.2/§2.2) |
| INT-002 Inbound HMAC + timestamp tolerance ±300s anti-replay | **ABSENT** (PARTIAL pattern only) | Payment verifies via PayPal's verify API (PayPalPaymentGateway.php:461) but there is no generic HMAC + timestamp-window layer anywhere; the `ratelimit` filter and CSRF exemption are unrelated primitives |
| INT-003 Outbound event sync: idempotency `(connector_id, event_id)`, ≤5s timeout, SSRF blocklist, circuit breaker | **ABSENT** | 0 hits for connector/circuit/ssrf; outbound calls exist only inside Payment (PayPal-Request-Id idempotency, FakePaymentGateway.php:90) and Asset (S3 SigV4) |
| Row 21 gate: "Enkripsi kredensial di Vault, verifikasi HMAC + anti-replay, circuit breaker & SSRF blocklist" | **ABSENT** | as above |

## 4. Proposed bounded responsibilities and non-responsibilities

Responsibilities (candidate): connector registry (allowed providers, per-tenant enablement), credential-reference storage encrypted via the encryption key, inbound connector webhook intake (HMAC + timestamp anti-replay), outbound signed event delivery worker with `(connector_id, event_id)` idempotency + delivery log, circuit breaker + SSRF blocklist + timeout policy, admin connector controls + audit.

Non-responsibilities: payment provider webhook verification and settlement (stays Payment), object storage/scanning (stays Asset), transactional email (stays Notification), payment credentials themselves (`payment.paypal.*` env contract, EXTERNAL-INTEGRATION-PLAN §1), analytics event capture (stays Analytics).

## 5. Dependencies and allowed direction

- Depends on: Notification outbox (`outbox_events`) as the event source for outbound sync (read via contract), Settings (per-tenant enablement keys if approved), Admin (audit writer + admin UI patterns), Identity (admin actor context).
- Direction: Hub → Notification outbox consumption; Hub → its own tables only; no hub writes into Payment/Asset/Notification tables. Payment's webhook lane remains Payment-owned (never migrated into a hub).

## 6. Candidate aggregates / entities / state machines

- Connector (aggregate): id, provider kind, credential ref (ciphertext), enabled, health (circuit state).
- ConnectorDelivery (aggregate): `(connector_id, event_id)` UNIQUE; state machine PROPOSED: `pending → delivering → delivered | failed_terminal` with bounded attempts (mirrors outbox discipline, modules/Notification/Application/OutboxProcessor.php:25-27,122-136).
- InboundWebhookReceipt: verify → redact → dedupe → record-only-unknown (the in-repo precedent per Wave C §1).
- CircuitBreakerState: closed/open-half-open with failure-count window.

## 7. Candidate commands / queries / events / contracts

Commands: RegisterConnector, RotateConnectorCredential, DisableConnector, IngestConnectorWebhook, DispatchOutboundEvent, ReplayDelivery. Queries: ListDeliveries, ConnectorHealth. Events: `integration.delivery_failed` (PROPOSED). Contracts: must reuse `OutboxInterface` (app/Common/Contracts/OutboxInterface.php) as event source, `AuditWriterInterface`, `ErrorResponse::json` envelope (app/Common/Http/ErrorResponse.php) for intake replies; the Payment webhook controller's reply contract (WebhookController.php:31-42) as the shape precedent.

## 8. Persistence ownership, migrations, constraints

- PROPOSED tables: `integration_connectors` (UNIQUE tenant+provider kind), `integration_credentials` (ciphertext + key version; never plaintext), `integration_webhook_receipts` (UNIQUE provider+external_event_id; signature_valid flag — mirrors payment_webhook_events), `integration_deliveries` (UNIQUE (connector_id, event_id), status, attempts, next_attempt_at, last_error), `integration_circuit_state`.
- Must NOT duplicate: `payment_webhook_events`, `payment_transactions`, `payment_attempts` (modules/Payment/Database/Migrations/2026-12-18-080000_CreatePaymentTables.php + namespacing migrations), `outbox_events`/`notification_attempts` (modules/Notification/Database/Migrations/2026-12-18-120000_CreateNotificationTables.php:46-123), the vendor `queue_jobs`/`queue_jobs_failed` provisioned tables (app/Commands/MigrationsGateCommand.php:72).

## 9. Authorization, scope, abuse controls, audit, retention

- Permissions: no `integration.*` constants exist (app/Common/Authorization/Permissions.php read in full — 26 constants, none); NEW constants (PROPOSED, e.g. `integration.connectors.manage`, `integration.deliveries.replay`) + matrix/docs updates required.
- Abuse: inbound intake rate limiting via existing `ratelimit` filter; SSRF blocklist (private/loopback/metadata IPs per SSOT §9 row, line 670) is NEW code — nothing exists today.
- Audit: every credential mutation and delivery replay through `AuditWriterInterface` — existing contract; secret material never in context (contract already forbids secrets, AuditWriterInterface.php:19-21).
- Retention: delivery-log retention window NEW policy (unapproved).

## 10. User-facing / admin workflows and failure states

Admin: register/rotate/disable connector (with credential never displayed post-save), view delivery log, replay a failed delivery (RBAC-gated), see circuit-open banner. Failure states: signature invalid → 401 + forensics row (pattern: WebhookController.php:71-88), circuit open → deliveries park with `Retry-After`-style backoff, SSRF-blocked target → hard fail + audit, credential decryption failure → fail-closed disable.

## 11. Business decisions needed

| Decision | Existing DEC id | Status |
|---|---|---|
| API/integration policy (allowed providers/connectors, data-sharing purpose) | referenced by name only in docs/audit/MODULE-28-MASTER-INVENTORY.md §5 ("API/integration policy") — no DEC number | unnumbered; fold into **DEC-035 PROPOSED** ("Integration connector allowlist & data-sharing policy") |
| Credential provisioning/rotation owner + secret-manager source | none — **DEC-036 PROPOSED** | new |
| Inbound webhook endpoint ownership & signing scheme per connector | none — **DEC-037 PROPOSED** | new |
| Outbound delivery retention + retry budget | none — **DEC-038 PROPOSED** | new |
| MVP gateway provider itself (PayPal) | **DEC-006** (PRD line 1584) | recorded CLOSED as PayPal per EXTERNAL-INTEGRATION-PLAN.md header |

## 12. MVP / post-MVP recommendation

**Recorded CONFLICT first:** docs/PRD-v2.2.md §4.2 line 249 lists "API publik/partner dan integrasi pihak ketiga" as Post-MVP, while the SSOT §11/§12 declares all 28 modules mandatory with a release gate (row 21, line 746; §11 posture sanity references INT-001 at line 707-710). Register row D21 records this exact conflict as unresolved. Recommendation (PROPOSED): POST_MVP is the only deferral that currently has a written PRD scope record for this domain — but because the SSOT gate contradicts it, the honest disposition stays OWNER_DECISION_REQUIRED until the owner either (a) ratifies the PRD §4.2 deferral against the SSOT gate or (b) funds an MVP hub. The one adjacent primitive that IS MVP load-bearing (payment webhook verification) already exists and stays in Payment. `owner approval status: NOT GRANTED`.

## 13. Test strategy

- Unit: HMAC verify vectors, timestamp tolerance boundary (±300s), circuit breaker transitions, SSRF blocklist matcher.
- DB integration: delivery UNIQUE (connector_id,event_id) dedupe; credential ciphertext round-trip; receipt forensics row on bad signature.
- Cross-module: outbox event → delivery exactly-once; replay idempotent.
- Security: secret never in logs/responses (grep-based lane), SSRF negative tests (169.254.169.254/10.0.0.0/8/127.0.0.1), replayed stale webhook rejected.
- Concurrency: two workers claiming the same delivery (atomic claim pattern like outbox).
- Browser smoke: admin connector CRUD + delivery log page.

## 14. DO NOT IMPLEMENT

- Do NOT fold the Payment webhook controller/verification into a hub (it is Payment-owned and CI-frozen; WebhookController.php:16-43).
- Do NOT build connector-specific adapters for PayPal/S3/SMTP under a hub root — those seams are ADR-0006/0021/0022/0023 frozen boundaries.
- Do NOT store connector secrets in plaintext or in settings KV (vendor settings table; ADR-0011/0012 ownership lines).
- Do NOT invent the connector allowlist, retention windows, or signing schemes (DEC-035..038 PROPOSED, unapproved).
- Do NOT add an SSRF "best effort" filter — SSOT §9 requires blocklist semantics; unapproved to soften.
- Do NOT count EXTERNAL-INTEGRATION-PLAN.md as implementation evidence (Inventory §2 row 21 wording).

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — PRD §4.2 records third-party integrations as Post-MVP while the SSOT §11/§12 release gate declares the domain mandatory; the two owner records conflict and the connector allowlist/credential-ownership decisions (DEC-035..036 PROPOSED) are unapproved.
