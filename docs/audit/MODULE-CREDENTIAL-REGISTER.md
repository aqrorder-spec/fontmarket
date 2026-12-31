# Module Credential Register (session 14; session-15 update; session-16 re-verification; session-17 note)
> **WO Phase 7 re-verification (2026-12-31, WO §10.1):** the batch is
> documentation + validator tooling only — no adapter, provider or transport
> path changed, so no credential NAME changed either. The zero-secrets posture
> re-verified at the Phase 7 heads: no `.env` in the tree; CI writes its
> throwaway per run; the browser smoke's `seed.json` (which carries a seeded
> test password) stays outside every uploaded artifact. Evidence run basis
> `52839620894` @ `da47b6e56d99…` (CI) and `52839621043` (Browser Agent
> Smoke) — both completed/success, verified first-hand through the Actions
> jobs API this session. The Finance payout-provider row stays
> BLOCKED — OWNER-GATED (DEC-011) exactly as below.


> Part of the module completion audit (owner order "MODULE COMPLETION
> AUDIT — FONTMARKET", 2026-12-22) + session-15 update (owner order
> "Fontmarket — Owner Decisions, Production Integration & Release
> Readiness": DEC-006 = PayPal, AWS S3 + local ClamAV, IDR/USD).
> **Names only — NEVER values.** No secret has been requested,
> committed, or echoed; the repository contains no `.env` file
> (verified) and CI writes a throwaway test `.env` per run. Audit
> baseline: main @ `497e2ec`, evidence runs `50930673550` (6b4d3e8) /
> `50932609291` (tip); session-15 baseline `1173b12`/`359fc72`
> (runs recorded in docs/PROGRESS.md session 15). **Session-16
> re-verification**: tip `236b1b9`, code-carrying run `50946738866` @
> `359fc72` (1165/4837 + Security 212/634) — zero secret values in
> tree RE-VERIFIED this session (no `.env` committed); every name row
> below re-checked against the landed adapters
> (SESSION-16-RECONCILIATION §3). **Session-17 note**: the checkout
> payment-route preflight (ADR-0025) requires NO new credential — the
> capability lookup reads the adapters' own declared currency lists
> with no credentials, no transport, and no OAuth token; the zero-secrets
> posture is unchanged at the session-17 code-carrying run `50965150340`
> @ `9d498ce`.
>
> Rule enforced: every credential below is recorded as a NAME + owner +
> lifecycle stage. **Session-15 change:** the REAL adapter env names for
> PayPal / S3 / clamd are now DEFINED by the landed adapters
> (ADR-0021/0022/0023); the VALUES remain owner-set and owner-rotated —
> the agent never holds, prints, or commits them.

## 1. Platform credentials (application-wide)

| Credential name (env key / config property) | Affected modules | Purpose | Environment | Secret owner | Status | Rotation |
|---|---|---|---|---|---|---|
| `database.default.hostname` / `database.default.username` / `database.default.password` / `database.default.database` | all (18) | MySQL 8.4 connection (PRD §13.1: credentials from environment only) | production + staging | owner / ops | **required now** at deploy | owner DB policy (backup-restore runbook) |
| `CI_ENVIRONMENT` | all | framework environment mode (`production` triggers the posture guard) | production | owner / ops | required now (non-secret value) | N/A |
| `email.protocol`, `email.SMTPHost`, `email.SMTPUser`, `email.SMTPPass`, `email.SMTPPort`, `email.SMTPCrypto` (Config\Email properties, CI4 .env convention) | Notification (transport), Identity (verification/reset emails) | SMTP relay for transactional email | production | owner | **required now** at deploy (dev/tests use the Null sender seam) | owner email-provider policy |
| `email.fromEmail`, `email.fromName` | Notification, Identity | sender identity | production | owner | required now (non-secret) | N/A |
| `cache.redis.host` / `cache.redis.port` / `cache.redis.password` (Config\Cache::$redis block — currently literal defaults; ADR-0018 file-cache MVP) | all (shared cache incl. rate-limit buckets) | Redis cache-aside handler swap | production, when Redis adopted | owner / ops | **later** (optional — file handler is the committed MVP posture) | owner infra policy |
| `FM_DEBUG_MIGRATE` | Admin/CI tooling | dev debug flag (non-secret) | development only | agent | N/A — dev-only | N/A |

## 2. Module-owned / provider credentials

| Credential name | Module | Purpose | Environment | Secret owner | Status | Rotation |
|---|---|---|---|---|---|---|
| `payment.provider` | Payment | gateway adapter selection — session-15 values: `fake` (default) \| `paypal` (ADR-0021; unknown id still throws `GatewayUnavailable` fail-closed) | production | owner | **DEFINED; value owner-set at deploy** | N/A |
| `payment.fakeWebhookSecret` | Payment | HMAC-SHA256 signing secret for the FAKE gateway webhook (dev/sandbox/test ONLY; default 'dev-secret'; never logged/echoed) | development / sandbox / CI | agent | **test/dev-only** — MUST NOT reach production | replace when real adapter lands |
| `payment.paypal.clientId` | Payment | PayPal REST app client id (ADR-0021 OAuth2 client-credentials) | sandbox + production | owner + provider | **DEFINED — OWNER-SET** (sandbox first; live app separate) | provider app policy |
| `payment.paypal.clientSecret` | Payment | PayPal REST app secret (Basic auth over the OAuth2 token fetch; never logged — transport failures carry method/path only) | sandbox + production | owner + provider | **DEFINED — OWNER-SET, SECRET** | provider app policy |
| `payment.paypal.webhookId` | Payment | webhook endpoint id from the developer portal — required input of PayPal's official verify-webhook-signature call | sandbox + production | owner + provider | **DEFINED — OWNER-SET** | portal re-subscribe changes it |
| `payment.paypal.apiBaseUrl` | Payment | NON-SECRET base URL; default `https://api-m.sandbox.paypal.com` (safe-by-default); live requires the explicit `https://api-m.paypal.com` | sandbox + production | owner | **DEFINED; sandbox default** | N/A |
| `asset.storageAdapter` | Asset | storage selection: `local` (default) \| `s3` (ADR-0022); raw-env resolution — read by the posture guard at the spark entry too | production | owner | **DEFINED; value owner-set at deploy** | N/A |
| `asset.s3.bucket` / `asset.s3.region` | Asset (storage), Delivery | S3 destination (NON-SECRET values; bucket must be private + Block Public Access, owner-configured) | production | owner | **DEFINED — OWNER-SET** | N/A |
| `asset.s3.accessKeyId` / `asset.s3.secretAccessKey` | Asset (storage), Delivery | S3 IAM principal keys — mandatory; missing values throw StorageAdapterException at construction (fail-closed) | production | owner + provider | **DEFINED — OWNER-SET; secret key is HIGH sensitivity** | IAM policy |
| `asset.s3.endpoint` / `asset.s3.pathStyle` / `asset.s3.useHttp` | Asset | optional S3-compatible gateway posture (NON-SECRET) | production | owner | DEFINED (optional) | N/A |
| `asset.scanner` | Asset | scanner selection: `noop` (default) \| `clamd` (ADR-0023); posture-guard visible | production | owner | **DEFINED; value owner-set at deploy** | N/A |
| `asset.clamd.host` / `asset.clamd.port` (TCP) OR `asset.clamd.socket` (unix; default `/var/run/clamav/clamd.ctl`) + `asset.clamd.timeoutSeconds` (default 30) | Asset | clamd daemon endpoint (NON-SECRET; host wins when both set); the daemon itself is owner-provisioned infrastructure | production | owner / ops | **DEFINED — OWNER-SET** | ops policy |
| Payout-transfer provider credentials | Finance | external transfer / reconciliation (DEC-011/014 — provider decision STILL TBD; names deliberately not invented for an adapter that does not exist) | production | owner + provider | **BLOCKED — OWNER-GATED (TBD DEC-011)** | provider policy |
| `FONTMARKET_ACK_UNSAFE_POSTURE` | Asset, Delivery, Payment, Identity (posture guard) | explicit owner acknowledgment while S3/AV/real-gateway are deferred (ERN-6 fail-closed boot guard). **Session-15 mechanic: with `asset.storageAdapter=s3` + `asset.scanner=clamd` selected, the posture is SAFE and the flag is no longer required — remove it when the real adapters are selected** (ADR-0022/0023) | production (interim) | owner | required ONLY while local/noop remain selected | remove when real adapters selected |
| MFA provider secrets (TOTP keys / auth-app enrollment) | Identity | MFA for privileged accounts (W1 owner half) | production | owner | **later** — W1 owner half; MfaPolicy is unit-proven, enrollment E2E pending | owner security policy |

## 3. Boundary rules (suite-enforced, not just documented)

- Settings module: **non-secret catalog only** — `SettingsCatalogTest`
  (run `50930673550`) proves secret keys are refused by the typed catalog;
  secrets must stay env/secret-manager controlled.
- Webhook secrets: never logged, never echoed (PRD §14.1 L6) —
  `FakeGatewayHmacTest` asserts constant-time comparison; the audit found no
  secret values anywhere in the tree.
- Repository automation PAT (push automation) lives OUTSIDE the app runtime
  in `upload/git.env` — not an application credential; never printed,
  never committed.

## 4. Summary counts

- Modules requiring external credentials at deploy: **Notification +
  Identity (shared platform SMTP), Payment (PayPal values), Asset +
  Delivery (S3 values + clamd endpoint)** — every NAME now defined by
  a landed adapter; values owner-set.
- Credential-FREE modules (no external credential in scope): Creator,
  License, Catalog, Search, Cart, Order, Checkout, Analytics,
  Promotion, Admin, Settings — CI-VERIFIED on their applicable lanes
  (session-14/15 audits).
- Credentials still BLOCKED on an OPEN business decision: **Finance
  payout-transfer provider set (DEC-011)** — names deliberately not
  invented for an adapter that does not exist.
- Secret values present in repository: **0** (verified this session;
  no .env committed, CI writes a per-run throwaway).
