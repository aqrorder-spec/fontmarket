# ARCHITECTURE — FontMarket Modular Monolith

## 1. System shape

Single CodeIgniter 4.7 deployment unit (modular monolith). Modules live under `modules/<Name>` with PSR-4 `Modules\<Name>` mapped in `app/Config/Autoload.php`. Shared kernel (deliberately tiny) lives in `app/Common`. Views centralized in `app/Views/{storefront,account,creator,admin}` (PRD §27.3). Vite compiles `resources/{css,js}` to `public/build` referenced via manifest bridge.

## 2. Layering (PRD §9.3, enforced by architecture tests)

```
Presentation (Controllers, ValidationTrait input validation)
   → Application (Command handlers / Query services; authorization at boundary)
        → Domain (entities, enums+state machines, VOs, policies, events; NO CI4/DB/HTTP deps)
   → Infrastructure (CI4 Models, Query Builder, repositories, adapters: storage/payment/queue)
```

- Controllers: no SQL, no pricing, no state transitions, no SDK calls.
- Domain: pure PHP (plus Common kernel).
- Application: orchestrates transactions + outbox events.
- Cross-module: read via Application Query Contracts; write via Application Contracts / domain events; **never** another module's models/tables.

## 3. Request flow (PRD §27.5)

```
HTTP → filters (CSRF except webhooks; session auth via Shield)
     → ActorContextFactory (once) → permission snapshot (once)
     → Controller validates input → Application use case
       (Authorizer check at boundary; object-level ownership check)
     → Domain + Infrastructure (single DB transaction when state changes)
     → Outbox append (same transaction) → post-commit queue: notifications/analytics/search
     → ViewModel (capability flags only) → view render (side-effect free)
```

## 4. Money, IDs, time

Money = `Common\Money\Money` (int minor units + currency). IDs = BIGINT PKs; public opaque refs = slug or `OpaqueId` (base62). Time via `Common\Time\Clock` (testable).

## 5. Events & outbox

Application handlers append `DomainEvent`s through `Common\Contracts\OutboxInterface` (shared-kernel contract; implemented by the Notification module, which owns `outbox_events`) inside the same DB transaction. Until Notification lands, `Common\Outbox\NullOutbox` is bound (logged no-op). A queue job (`OutboxProcessor`) publishes them in-process to registered handlers (Notification dispatcher, Analytics recorder, Search indexer). Events carry name, occurredAt, aggregate id, payload, correlation id, schema version.

## 6. Storage & delivery (PRD §27.4)

`Asset` module owns `ObjectStorageInterface` with LocalAdapter (default; `writable/storage/{public,private}`, private denied by .htaccess) and S3Adapter (SigV4 signer, presigned GET with short TTL). Uploads: server-created `asset_upload_sessions` + opaque object key; controlled POST endpoint; scan job (queue) validates size/extension/MIME magic/checksum → lifecycle `initiated→…→ready`. Download: Delivery module grant flow after entitlement + limit checks; presigned URL minted only at that moment.

## 7. Payments (PRD §6.6)

`PaymentGatewayInterface` (createPayment/verifyWebhook/refund/getTransaction) + `FakeGateway` (tests + local dev) + `MidtransAdapter`/`XenditAdapter` scaffolds (HTTP via CI4 CURLRequest; credentials env-only). Webhook endpoint: CSRF-exempt, signature+amount+currency verification, provider event id unique constraint, idempotent transition handling; effects post-verification: order→paid, entitlement issuance (License), ledger entries (Finance), notifications.

## 8. Security posture

Shield session auth; deny-by-default permissions (matrix in docs/permission-matrix.md); rate limiting on auth/checkout/webhook; validation allowlists; prepared statements only; uploads quarantined; secrets env-only; logs redacted (no tokens/keys/presigned URLs); audit writer on privileged actions; IDOR-checked object ownership in every use case.

## 9. Observability

Correlation id per request/job (Common\Log\CorrelationId); structured log lines `ts level env module action correlationId actor? result`; analytics_events for funnel; health endpoints internal-only; queue failures → `failed_jobs` table (queue package) with retry/backoff.

## 10. Environments

dev = MySQL + file cache + database queue + local storage; staging/prod = same + S3 + real gateway (config-switched by env vars). `.env.example` documents every variable; no secret defaults.
