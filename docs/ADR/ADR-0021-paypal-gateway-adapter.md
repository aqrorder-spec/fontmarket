# ADR-0021 — Real PayPal gateway adapter over the frozen PaymentGatewayInterface seam (DEC-006 closed)

- **Status**: ACCEPTED (2026-12-22, session 15; owner decision
  "DEC-006 — Payment Gateway: Selected provider: PayPal" confirmed as
  a project requirement)
- **Context**: DEC-006 was the only open payment-provider decision; the
  seam (`PaymentGatewayInterface` + Gateway VO set) was designed
  provider-first (ADR-0006) with only `FakePaymentGateway` registered
  (fail-closed `GatewayUnavailable` for any other id). The owner has
  now fixed the provider. PayPal's currency capability is checked
  against PayPal's own REST currency list (2026-12-22,
  `developer.paypal.com/api/codes/currency`, page dated 2026-11-25) —
  USD is supported, **IDR is NOT on the list** (see Consequence 3).

## Decision

1. **Adapter**: `Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway`
   implements the FROZEN seam — no provider SDK dependency, no change to
   the Order domain, no provider-specific business logic outside the
   adapter family (owner requirement: keep the gateway abstraction).
   Registration: `DatabaseProvider::paymentGateway()` match arm
   `'paypal' => PayPalPaymentGateway::fromEnvironment()`; unknown ids
   still throw `GatewayUnavailable` (fail-closed).
2. **API surface** (PayPal REST, Orders v2 + Webhooks v1):
   - `createPayment` = POST `/v2/checkout/orders` (intent CAPTURE,
     server-verified amounts from the Order snapshot, `custom_id` =
     order number anchor, `PayPal-Request-Id` header = checkout
     idempotency key; approve link = buyer redirect);
   - `statusFor` = GET `/v2/checkout/orders/{id}` (reconciliation; maps
     COMPLETED→`succeeded` with capture id + amount; 404→null; other
     statuses noted);
   - `refund` = POST `/v2/payments/captures/{captureId}/refund` (rides
     the capture id; amount server-computed);
   - `verifyWebhook` = POST `/v1/notifications/verify-webhook-signature`
     — PayPal's OWN verification service (official requirement): the
     five transmission headers (`PayPal-Auth-Algo`, `PayPal-Cert-Url`,
     `PayPal-Transmission-Id`, `PayPal-Transmission-Sig`,
     `PayPal-Transmission-Time`) + webhook id + the exact event object
     go back to PayPal; only `SUCCESS` passes. ANY failure (missing
     header, malformed body, FAILURE verdict, transport failure) throws
     `WebhookSignatureInvalid` — never a soft pass. Duplicate delivery /
     replay remain handled by the existing `payment_webhook_events`
   `UNIQUE(provider_event_id)` idempotency anchor (PAY-004) — no
   provider-specific dedupe invented.
3. **Currency capability gate**: the adapter refuses currencies outside
   PayPal's official REST list BEFORE any provider I/O
   (`UnsupportedCurrency::forProvider`). **IDR is not on that list**,
   so an IDR order fails closed at the adapter; the marketplace currency
   set stays IDR+USD (ADR-0024), which makes "how IDR orders are paid"
   an explicit owner decision (TBD register: DEC-IDR-PAYMENT-ROUTE).
   Options that exist (owner decides, never the agent): restrict PayPal
   payments to USD orders; approve a conversion/settlement posture with
   a real rate source (which would be a new business decision); or add a
   second provider for IDR. No exchange-rate source, conversion policy,
   or settlement rule is invented.
4. **Transport + credentials**: injectable `PayPalHttpTransport` seam
   (production = cURL: TLS peer+host verification ON, timeouts, no
   redirects, HTTPS-only); OAuth2 client-credentials token cached
   in-memory with an expiry margin; credentials ONLY from environment
   (`payment.paypal.clientId/clientSecret/webhookId`, names in the
   credential register) — unconfigured ⇒ `GatewayUnavailable` at first
   use (fail-closed, never a silent fallback).
5. **Sandbox vs live separation**: the default base URL is
   `https://api-m.sandbox.paypal.com` (safe-by-default); live requires
   the explicit env `payment.paypal.apiBaseUrl=https://api-m.paypal.com`.
   CI tests use the scripted fake transport and are explicitly labeled
   MOCK — they prove request/response contracts, not connectivity.
   Sandbox verification (real sandbox credentials) and live
   verification are owner-side steps (EXTERNAL-INTEGRATION-PLAN.md).
6. **Webhook route fix**: `WebhookController` now forwards the FULL
   inbound header map (the previous code hard-coded `X-Fake-Signature`
   only — PayPal's transmission headers would never have reached the
   adapter).

## Consequences / risks

- Owner must configure PayPal sandbox credentials for the webhook
  simulator + sandbox checkout round-trip; agent-side evidence cannot
  substitute for it (GitHub-verifiable work only, per the execution
  constraint).
- The official verification service requires API credentials on every
  webhook; an offline-crypto alternative (cert download + local sig
  check) is a documented future option, not implemented (no invented
  crypto).
- IDR orders + PayPal = fail-closed today; the owner's chosen IDR
  route is a release-blocking decision recorded as TBD.
