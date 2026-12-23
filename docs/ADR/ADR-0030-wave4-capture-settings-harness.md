# ADR-0030 — Wave 4: PayPal server-side capture + enforced settings + sandboxed preview + local drill harness

- **Status:** ACCEPTED (2026-12-24, production-readiness remediation wave 4 — PAY-005 capture,
  residual SET-001/CAT-001/NOT-002, MinIO/ClamAV/Mailpit harness drills; plan
  `docs/plans/2026-12-24-wave4-payment-capture-harness-residuals.md`)
- **Context:** the audit's wave 4. REA re-verification against `main @ 2b0b338` confirmed every
  finding: (1) the PayPal adapter opened Orders-v2 sessions with `intent=CAPTURE` but NOTHING in
  the codebase ever POSTed the capture — with the Orders-v2 flow the merchant backend must capture
  after buyer approval, so a real PayPal checkout could never complete (no capture → no
  `PAYMENT.CAPTURE.COMPLETED` webhook source → reconciliation reads `APPROVED`/pending forever);
  (2) `SuspendProduct` was the only public-visibility transition missing the cache-namespace bump
  (a suspended product kept serving from the public cache up to the 300 s TTL ceiling);
  (3) the admin notification-template preview rendered the persisted `body_html` RAW in the
  document (a stored-XSS vector through admin-authored template bodies); (4) the runtime settings
  surface was write-only — persisted, audited, cache-invalidated values consulted by NOTHING (the
  Delivery module's own docblocks said "flip to a positive int once the marketplace policy lands");
  (5) the owner-side integration drills had no local stand-in environment.

## Decisions

1. **Capture is a first-class gateway-seam capability (PAY-005).** `PaymentGatewayInterface`
   gains `capture(providerReference, idempotencyKey): PaymentGatewayStatus` (additive, like the
   wave-3 repo seams; adapters that cannot capture throw `GatewayUnavailable` — the "final
   methods follow provider capabilities" rule). `PayPalPaymentGateway::capture()` POSTs
   `/v2/checkout/orders/{id}/capture` with the STABLE `PayPal-Request-Id`; COMPLETED→succeeded,
   DECLINED→failed; HTTP 422 (order not approved) and missing-capture responses fail closed typed.
   `FakePaymentGateway::capture()` is the deterministic capture-capable peer of `statusFor`.
2. **The buyer's return landing is the capture trigger — `CapturePendingPayment`** (frozen
   cross-module seam `CapturePendingPaymentInterface`, bridged through the Checkout
   `PaymentProvider`). It resolves the order's pending attempt, captures with the stable key
   `cap-<initiation idempotency key>`, cross-checks the reported amount/currency against the
   ATTEMPT row, and settles successes through the SHARED `SettlePaymentSucceeded` protocol
   (audit action `payment.captured`, synthetic anchor `capture-<ref>` — a later real webhook
   short-circuits on its own anchor). DECLINED captures close as NO-EFFECT: the
   `PAYMENT.CAPTURE.DENIED` webhook lane OWNS the failure-lane state transitions — exactly one
   serialized failure writer, never two divergent ones. Gateway refusals (422 unapproved, outage)
   propagate to the landing, which catches, logs, and still renders the payment status: the browser
   landing was never proof of payment (PRD §6.6) and still is not.
3. **The mock PayPal HTTP lane rides the REAL transport over loopback HTTP.**
   `CurlPayPalHttpTransport` allows plain `http://` ONLY for loopback hosts (127.0.0.0/8, ::1,
   localhost — the cURL protocol mask is computed per request; remote hosts stay https-only by
   construction, and the protocol-mask lane proves the refusal). A standalone fake PayPal HTTP
   server (`tests/_support/Payment/fake_paypal_http_server.php`, the fake-clamd-server pattern:
   ready marker, request journal, mode-scripted responses) lets the REAL cURL transport be
   exercised over a real socket — MOCK-labeled, never live. Gateway adapters are now memoized
   per provider per process (the fake's in-memory sandbox sessions were effectively per-command).
4. **Settings become ENFORCED, scoped by TBD discipline (SET-001).** `Marketplace
   .downloadAttemptLimit`/`.downloadUrlTtlSeconds` flow through a new Delivery-owned policy seam
   (`DeliveryPolicyInterface` + `SettingsBackedDeliveryPolicy`: catalog-bounds clamp on read,
   DeliveryRules constants as the documented fallback) consumed at EXECUTION time by
   `EntitlementAuthorizationQuery` and `RequestDownload` (a settings change takes effect without
   a process restart). `Marketplace.maintenanceMode` becomes a URI-pattern-wired filter
   (shopping surfaces 503 + maintenance page; admin/auth/account stay reachable; a settings-read
   failure degrades to mode-off, logged). `Marketplace.siteName` renders through the
   `site_name()` presentation helper (titles/header/footer; env key stays the bootstrap
   fallback). `platformFeePercent` (DEC-010), `activePaymentProviders` (deployment env posture
   per ADR-0027) and `defaultCurrency` (DEC-008) stay deliberately UNWIRED — TBD protection.
5. **Suspended-product cache invalidation and sandboxed preview (CAT-001/NOT-002).**
   `SuspendProduct` bumps `CATALOG_PRODUCTS`+`CATALOG_COLLECTIONS` after the commit (every
   public-visibility transition now invalidates). The template preview renders inside
   `<iframe sandbox srcdoc>` — no allow-scripts, no allow-same-origin: the visual preview is
   preserved while script execution is structurally impossible; an escaped source block rides
   beside it.
6. **The local-integration drill kit.** `deploy/local-harness/docker-compose.yml` (MinIO, ClamAV
   clamd, Mailpit — loopback-only, throwaway local credentials) +
   `docs/runbooks/LOCAL-INTEGRATION-HARNESS.md` + `spark harness:drill`
   (`Common\Harness\HarnessDrill`): three drills through the app's OWN adapter seams (storage
   round-trip, clamd EICAR+clean verdicts, SMTP probe) with fail-closed reporting — a FAIL is
   exit-1; a SKIP (nothing configured) never masquerades as success. EICAR test bytes are
   assembled from parts so the literal signature never sits in the tree. `env.example` is
   refreshed to the env keys the code actually reads (ADR-0021/0022/0023 names).

## Evidence tiers (kept distinct)

- MOCK-CONTRACT: adapter contract lanes over the scripted transport (`PayPalGatewayTest`
  capture section) — labeled mock, never provider integration.
- MOCK-HTTP-lane: the loopback fake-server lanes (`PayPalHttpTransportLaneTest`) — the real
  cURL transport over a real socket; still labeled mock; no live connectivity.
- LOCAL-HARNESS: the compose + `spark harness:drill` evidence — real protocol traffic against
  local services, owner-executed; distinct from both.
- OWNER-SANDBOX/OWNER-PRODUCTION: unchanged — the PayPal/sandbox and production steps of the
  external integration plan stay owner-side and are never implied by any of the above.

## Consequences

- A real PayPal checkout now completes: approve → return → capture → shared settlement → order
  `paid`; the webhook and reconciliation lanes remain the authoritative/sweep closes with their
  own anchors, and a double landing replays one provider capture (PayPal-Request-Id + the
  settlement's ALREADY_SETTLED close).
- Settings writes are now behavior: download windows/caps and the maintenance switch take effect
  live; the admin settings form's values are no longer write-only. The financial TBDs stay open
  until their DEC decisions — the ledger documents the deliberate unwiring.
- The admin template preview is safe against hostile template bodies by construction (sandbox
  attribute), while remaining a useful preview.
- New seams to maintain: `capture()` on every gateway implementer (fake/PayPal/scripted doubles/
  CI child), `DeliveryPolicyInterface`, `CapturePendingPaymentInterface`, the loopback-http
  transport allowance, and the drill kit (compose + command).
