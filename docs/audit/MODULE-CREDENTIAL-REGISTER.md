# Module Credential Register (session 14)

> Part of the module completion audit (owner order "MODULE COMPLETION
> AUDIT — FONTMARKET", 2026-12-22). **Names only — NEVER values.** No secret
> has been requested, committed, or echoed; the repository contains no `.env`
> file (verified) and CI writes a throwaway test `.env` per run. Audit
> baseline: main @ `497e2ec`, evidence runs `50930673550` (6b4d3e8) /
> `50932609291` (tip).
>
> Rule enforced: every credential below is recorded as a NAME + owner +
> lifecycle stage. Real provider credentials (S3, AV, payment gateway, real
> SMTP production values) are **BLOCKED — OWNER-GATED**: they arrive with
> W3/W4/W6 owner work; the audit invents no names for adapters that do not
> exist yet.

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
| `payment.provider` | Payment | gateway adapter selection (DEC-006 TBD; default `fake`; unknown id throws `GatewayUnavailable` — fail-closed) | production | owner (PO decision) | **BLOCKED — OWNER-GATED** (non-secret value, but gated on DEC-006) | N/A |
| `payment.fakeWebhookSecret` | Payment | HMAC-SHA256 signing secret for the FAKE gateway webhook (dev/sandbox/test ONLY; default 'dev-secret'; never logged/echoed) | development / sandbox / CI | agent | **test/dev-only** — MUST NOT reach production | replace when real adapter lands |
| Real gateway credential set (merchant/server keys + provider webhook signing secret) | Payment | live charge/settle/refund + webhook verification on the chosen provider | production | owner + provider | **BLOCKED — OWNER-GATED** (W4/DEC-006); names to be defined by the real adapter implementation — deliberately NOT invented here | provider policy |
| S3 credential set (access key / secret key / bucket / region — names to be defined by the real `ObjectStorageInterface` adapter) | Asset (storage), Delivery (streaming) | private object storage (W3) | production | owner + provider | **BLOCKED — OWNER-GATED** (W3; `S3SigV4UnavailableAdapter` is the fail-closed stand-in, no env keys defined yet) | provider policy |
| Real AV/malware-scanner credential set | Asset | upload scanning (W3) | production | owner + provider | **BLOCKED — OWNER-GATED** (W3; `NoopAssetScanner` is dev-only; production boots fail-closed) | provider policy |
| Payout-transfer provider credentials | Finance | external transfer / reconciliation (DEC-011/014) | production | owner + provider | **BLOCKED — OWNER-GATED** (W4) | provider policy |
| `FONTMARKET_ACK_UNSAFE_POSTURE` | Asset, Delivery, Payment, Identity (posture guard) | explicit owner acknowledgment that S3/AV/real-gateway are deferred (ERN-6 fail-closed boot guard) | production (interim) | owner | required now until W3/W4 land (non-secret flag) | remove the day real adapters land |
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

- Modules requiring external credentials now-at-deploy: **Notification,
  Identity (shared SMTP transport)** — platform SMTP.
- Modules whose credentials are BLOCKED on owner-gated provider decisions:
  **Payment, Asset, Delivery, Finance** (+ Identity MFA later via W1).
- Secret values present in repository: **0** (verified this audit; no .env
  file committed, CI writes a per-run throwaway).
