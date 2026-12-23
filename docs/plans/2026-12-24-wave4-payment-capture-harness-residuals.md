# Wave 4 — Payment capture close-out + local-integration harness + residual findings (2026-12-24)

> Superpowers pipeline deliverable (REA → this plan → TDD batches → review → push-per-batch).
> Scope recorded in `docs/plans/2026-12-23-production-readiness-remediation.md` §Batch 3+ and the
> production-readiness ledger's Wave-4 row (PAY-005 capture + mock PayPal HTTP lane, MinIO/ClamAV/
> Mailpit local-harness drills, residual SET-001 / CAT-001 cache invalidation miss / NOT-002 raw
> HTML preview). Every finding below was REA-verified against `main @ 2b0b338` before planning.

## Execution model (unchanged from wave 3)

- Local lane: static PHP 8.4.13 (`/home/z/php/bulk/php`) — full `Tests` + `Security` suites on
  SQLite, schema-contract fixtures + `--check-only`. MysqlConcurrency stays CI-only.
- Push policy (client rule #5): push to `main` with PAT when a BATCH completes and the local
  suite is green; monitor the Actions run to completion before the next batch.
- Each batch = logical commits + docs ledger updates (SDD_LEDGER/PROGRESS/MEMORY/TRACEABILITY).

## Batch A — PAY-005: PayPal server-side capture + mock HTTP lane

REA finding: `PayPalPaymentGateway::createPayment` opens Orders-v2 sessions with
`intent=CAPTURE`, but NOTHING in the codebase ever calls
`POST /v2/checkout/orders/{id}/capture` — with the Orders-v2 flow the merchant server must
capture after buyer approval, so a real PayPal checkout can never complete: no capture, no
`PAYMENT.CAPTURE.COMPLETED` webhook source, and reconciliation reads `APPROVED` (= pending)
forever.

| # | Task | Files | Test |
|---|------|-------|------|
| A1 | Seam: additive `capture(providerReference, idempotencyKey): PaymentGatewayStatus` on `PaymentGatewayInterface` (adapters that cannot capture throw `GatewayUnavailable` — same "final methods follow provider capabilities" rule as refunds). | `modules/Payment/Domain/Contracts/PaymentGatewayInterface.php` | interface existence + fake implementation lanes |
| A2 | `PayPalPaymentGateway::capture()` — POST `/v2/checkout/orders/{id}/capture`, header `PayPal-Request-Id` = stable capture key; parse order `status` + first capture `{id, amount{value,currency_code}, custom_id}` → `PaymentGatewayStatus`; `COMPLETED→succeeded`, `DECLINED/…→failed`; HTTP 422 (order not approved) → typed `GatewayUnavailable` (fail-closed, landing stays safe). | `PayPalPaymentGateway.php` | `PayPalGatewayTest` capture contract lanes over the scripted fake transport (mock-contract tier, labeled MOCK) |
| A3 | `FakePaymentGateway::capture()` — deterministic peer of `statusFor`: known session reference → `succeeded` + the session's server-known amounts (capture-capable fake for local flows + unit lanes). | `FakePaymentGateway.php` | unit lane in `FakeGatewayHmacTest` or new `FakeGatewayCaptureTest` |
| A4 | Transport loopback lane: `CurlPayPalHttpTransport` allows plain `http://` ONLY for loopback hosts (127.0.0.1/::1/localhost) — remote hosts stay `CURLPROTO_HTTPS`-only by construction; plus a standalone fake PayPal HTTP server (OAuth token + capture endpoints, mode-scripted, request journal) so the REAL cURL transport is exercised over real HTTP on 127.0.0.1 (labeled MOCK; never live). | `CurlPayPalHttpTransport.php`, `tests/_support/Payment/fake_paypal_http_server.php` | `PayPalHttpTransportLaneTest` (socket server + PHP_BINARY child process, clamd-fake pattern: ready marker + journal) |
| A5 | Application command `CapturePendingPayment`: locate the order's latest pending attempt, cross-check amount/currency against the ATTEMPT row (trusted snapshot), call `gateway->capture(reference, stable key)`, route `succeeded` → `SettlePaymentSucceeded::settle` (audit action `payment.captured`, synthetic event anchor `capture-<ref>` — webhook anchor untouched) and `failed` → the failed-lane semantics (attempt-row lock + canonical re-read + terminal FAILED, mirroring `ProcessWebhook::applyPaymentFailed`); `already-settled`/no-attempt close as no-effect. | `modules/Payment/Application/Commands/CapturePendingPayment.php` + `Config/Services.php` | unit lane `CapturePendingPaymentTest` (settle routing, amount mismatch no-effect, DECLINED lane, idempotent re-entry, missing reference) |
| A6 | Return landing: `CheckoutController::return()` — the existing `checkout-return` route changes from `show` alias to the capture-on-return action; capture failures are caught + logged, the landing still renders the payment status (browser landing is not proof of payment; webhook stays authoritative). | `modules/Checkout/Presentation/CheckoutController.php`, `modules/Checkout/Config/Routes.php` | feature lane `CheckoutReturnCaptureTest` (fake provider round-trip: confirm → return → captured/settled state visible; capture refusal path renders) |

## Batch B — Residual findings (CAT-001, NOT-002, SET-001)

| # | Task | Files | Test |
|---|------|-------|------|
| B1 | CAT-001 (REA): `SuspendProduct` (published→suspended) is the ONLY product-visibility command missing `CacheAside::invalidate(CATALOG_PRODUCTS, CATALOG_COLLECTIONS)` after commit (`ResolveSuspension`/`ArchiveProduct`/`PublishProduct`/`DecideProduct` all invalidate) — a suspended product keeps serving from the public cache up to the 300 s TTL ceiling. Fix: add the invalidation after the commit + regression lane (cache a public read, suspend, re-read → the product is gone). | `modules/Catalog/Application/Commands/SuspendProduct.php` | unit/integration lane `SuspendProductCacheInvalidationTest` |
| B2 | NOT-002 (REA): `app/Views/admin/notifications/templates.php:81` renders the template preview body RAW (`<?= $preview['bodyHtml'] ?>`) — a stored-XSS vector through admin-authored template bodies. Fix: render the preview inside `<iframe sandbox srcdoc>` (no allow-scripts/no allow-same-origin — the visual preview is preserved, script execution impossible) + keep an escaped HTML-source block beside it. | `app/Views/admin/notifications/templates.php` | feature lane: template body containing `<script>` renders as sandboxed srcdoc + escaped source; no unescaped script element in the admin document |
| B3 | SET-001 (REA): the settings surface is write-only — persisted+audited+invalidated values are consulted by NOTHING. Wire the enforcement the code itself declares (the rest stay TBD-blocked, never invented): (1) `Marketplace.downloadAttemptLimit` → Delivery attempt-limit (`EntitlementAuthorizationQuery` + `RequestDownload` bound check; 0 = uncapped per catalog semantics); (2) `Marketplace.downloadUrlTtlSeconds` → download grant TTL (`RequestDownload`, bounds 30..3600 catalog-enforced); (3) `Marketplace.maintenanceMode` → a `maintenance` route filter: 503 maintenance page for the storefront/search/cart/checkout groups (admin/auth/account stay up so the operator can turn it off), read through the settings seam; (4) `Marketplace.siteName` → layout titles/header through a `site_name()` presentation helper (settings seam; env key stays the fallback for pre-store boot). `platformFeePercent` stays TBD DEC-010, `activePaymentProviders` stays deployment-env posture (ADR-0027), `defaultCurrency` stays TBD DEC-008 — documented as deliberately unwired. | `modules/Delivery/**`, `Common/Filter/MaintenanceFilter.php`, `app/Config/Filters.php`, `app/Common/functions.php`, layouts | unit lanes: delivery limit/TTL from the settings seam (0=uncapped); feature lane: maintenance on → storefront 503 page + admin reachable, off → storefront renders; siteName rendered from the store |

## Batch C — MinIO/ClamAV/Mailpit local-harness drills

| # | Task | Files | Test |
|---|------|-------|------|
| C1 | Local harness composition: MinIO (S3-compatible), ClamAV clamd, Mailpit (SMTP catch-all) with healthchecks + service wiring documented against the existing env keys (`asset.s3.endpoint`/`pathStyle`, `asset.clamd.*`, `email.SMTPHost`/Port). No secrets in source; everything env-provided. | `deploy/local-harness/docker-compose.yml` | structural: compose file validates (`docker compose config` is owner-side; CI lane = yaml parse + key assertions via a fixtures script) |
| C2 | Drill runbook: the owner-side procedures for the three EXTERNAL-INTEGRATION-PLAN drill sets (S3 upload/failure/delivery; clamd clean/infected/outage; mail send/capture), mapped to the harness services with expected outcomes + evidence to record. | `docs/runbooks/LOCAL-INTEGRATION-HARNESS.md` | docs review |
| C3 | `spark harness:drill` command: runs storage (put/read-back/probe object), scanner (EICAR bytes → rejected + clean bytes → passed), mail (probe send) through the CONFIGURED app adapters; per-drill PASS/FAIL/SKIP report, exit 1 on any FAIL, fail-closed posture; no network in unit tests (fakes). | `app/Commands/HarnessDrillCommand.php` | unit lanes for the drill logic with fakes (pass/fail/skip + exit semantics) |

## Verification gates (every batch)

1. Local: `php vendor/bin/phpunit --testsuite Tests` + `--testsuite Security` green (SQLite lane).
2. Local: `php tests/run-schema-contract-fixtures.php` green (no schema change expected in B/C; A adds none).
3. Docs: ADR-0030 (capture seam + loopback test allowance + settings enforcement scope + sandboxed preview), remediation ledger rows, SDD_LEDGER, PROGRESS, MEMORY, TRACEABILITY committed with the batch that earns them.
4. Remote: Actions run for the pushed batch completes green (main CI + schema-contract-matrix).
