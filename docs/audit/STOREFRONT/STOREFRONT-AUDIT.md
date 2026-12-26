# STOREFRONT Workflow Audit — Findings & Dispositions

> Audit of record: [FONTMARKET-STOREFRONT-REAUDIT-2026-12-26-v1.md](FONTMARKET-STOREFRONT-REAUDIT-2026-12-26-v1.md) (imported verbatim; audited HEAD `39577c5`, decision **HOLD storefront checkpoint**). This file tracks the agent-side remediation batches and the owner-side gates, mirroring the HARNESS audit-trail convention. No closure may be claimed without evidence; owner-side items are never implied green by CI.

## Findings ledger

| Finding | Severity | Disposition |
|---|---|---|
| FM-ST-01 root URL renders the stock CI4 welcome page | P1 | OPEN — remediation Batch B (re-audit §8 order) |
| FM-ST-02 product detail has no add-to-cart/purchase action | P1 | OPEN — remediation Batch B |
| FM-ST-03 password reset race (persist before atomic consume; no transaction) | P1 | CLOSED agent-side 2026-12-26 — Batch A (`docs/plans/2026-12-26-storefront-fm-st-batch-a-identity-correctness.md`; serialized claim-first transaction + the real concurrent MySQL lane; see §1) |
| FM-ST-04 email verification consumes the one-time token on GET | P1 | CLOSED agent-side 2026-12-26 — Batch A (side-effect-free GET confirmation page + deliberate CSRF-protected POST; prefetch lane; see §1) |
| FM-ST-05 MFA policy not enforced in login | P1 | OWNER DECISION — factor/provider + privileged groups; do not invent a mechanism (re-audit disposition retained) |
| FM-ST-06 password reset does not invalidate other sessions | P1 | OWNER DECISION — session-revocation policy; recorded as hardening item |
| FM-ST-07 wishlist manageable but product-to-wishlist UX missing | P2 | OPEN — remediation Batch C |
| FM-ST-08 newsletter/subscribe workflow absent | P2 | OWNER DECISION — scope/product semantics ("subscribe" must be defined before any implementation) |
| FM-ST-09 specimen preview `data-fm-specimen-preview"` attribute malformed | P2 | OPEN — remediation Batch C (one-character source fix + rendered-markup regression) |
| FM-ST-10 password-reset email ignores transport `false` return | P2 | CLOSED agent-side 2026-12-26 — Batch A (`delivered` audit context without enumeration; see §1) |
| FM-ST-11 shared CI4 email service not cleared before reuse | P2 | CLOSED agent-side 2026-12-26 — Batch A (`clear(true)` before each message + real-class state-isolation lanes; see §1) |
| FM-ST-12 default sender `no-reply@fontmarket.invalid`; real SMTP MANUAL-REQUIRED | P1 release gate | OWNER GATE — production sender domain/SMTP/DNS/bounce evidence; re-audit acceptance incl. boot/configuration guard → remediation Batch D remainder + owner-side proof |
| FM-ST-13 Engagement status inconsistent across source and audit docs | P2 | OPEN — remediation Batch E (ledger/matrix reconciliation vs ADR-0026) |
| FM-ST-14 load testing catalog-only; staging evidence absent | P2 | OWNER/STAGING GATE — extended k6 journeys + recorded staging run |

## 1. Batch A closure record (2026-12-26) — identity correctness + email observability

**Scope:** FM-ST-03 + FM-ST-04 + FM-ST-10 + FM-ST-11 per the re-audit's recommended next batch (§8: "execute Batch A … test-first"). Baseline `b568673` / CI [51899231452](https://github.com/aqrorder-spec/fontmarket/actions/runs/51899231452) SUCCESS; all four source claims re-verified first-hand at HEAD (`git diff 39577c5..b568673` over the identity/email surfaces is empty).

- **FM-ST-03 (P1) CLOSED:** `ResetPassword::handle()` now runs claim-first inside ONE `DatabaseProvider::transact()` — the atomic conditional consumption is the row-lock claim; a parallel request blocks on the row and reads `consumed_at NOT NULL` (0 affected rows → false) BEFORE any password write can interleave; a password-persistence failure throws → full rollback → the same link stays retryable; audit moves to after-commit (RegisterUser precedent). Real concurrency evidence: `tests/mysql-concurrency/ResetPasswordConcurrencyTest.php` drives the REAL command through two independent CI4-booted child processes over the migrated MySQL 8.4 schema — exactly one winner, the persisted `auth_identities.secret2` verifies against the WINNER's password only, one consumption, one completed audit row.
- **FM-ST-04 (P1) CLOSED:** `GET auth/verify` renders the confirmation view with zero state change (prefetch/scanner-proof — asserted with a double-GET lane); the deliberate CSRF-protected, rate-limited `POST auth/verify` consumes the token; single-use/expiry/generic-rejection semantics unchanged; the emailed link URL is unchanged and now lands on the confirmation page.
- **FM-ST-10 (P2) CLOSED:** `RequestPasswordReset` inspects the transport boolean (and the Throwable path) and audits `'delivered' => true/false` — the `RequestEmailVerification` convention; the client flash stays generic (no enumeration).
- **FM-ST-11 (P2) CLOSED:** `CiEmailSender::send()` calls `clear(true)` on the shared CI4 email service before configuring each message; unit lanes run against a `RecordingEmail` subclass of the REAL framework Email class with staged CC/BCC/reply-to/header/attachment leftovers and prove no state crosses messages (including the failed-send posture, where CI4's own auto-clear does not run).

**Batch evidence:** plan [docs/plans/2026-12-26-storefront-fm-st-batch-a-identity-correctness.md](../../plans/2026-12-26-storefront-fm-st-batch-a-identity-correctness.md); audit record + verbatim re-audit import + findings ledger @ `fa37a3b`; fix @ `3108961`; CI-feedback rounds @ `df63881` (run [51935614265](https://github.com/aqrorder-spec/fontmarket/actions/runs/51935614265): docblock prose `set*/clear*` contained an early comment-close `*/` → parse error) and @ `36ea401`/`32bf582` (runs [51936007974](https://github.com/aqrorder-spec/fontmarket/actions/runs/51936007974) / [51936571818](https://github.com/aqrorder-spec/fontmarket/actions/runs/51936571818): CI4 `setSubject()` writes no `$subject` property — the raw value lives in `tmpArchive['subject']` and the 'Subject' header is MIME Q-encoded; the capture reads the raw value the application handed the transport). **GREEN: [51937199534](https://github.com/aqrorder-spec/fontmarket/actions/runs/51937199534) @ `32bf582`** — Tests 1853/8407 (+36 env-gated skips), Security 260/834, **MysqlConcurrency 36 tests / 2280 assertions, zero skips** (the new ResetPasswordConcurrencyTest is the +1), migrations:gate inventory/pre/post PASSED, composer audit 0, vite build. No migration/schema path touched — PK/FK property audit N/A; `migrations:gate` manifest unchanged and PASSED.

**Gate status after Batch A:** the storefront workflow checkpoint REMAINS **HOLD** — the re-audit's minimum blocker set is only partially retired (FM-ST-03/04 closed; FM-ST-01/02/09/12 still open/owner-gated). Next recommended agent-side batch per the re-audit §9: Batch B (root storefront + product-detail purchase CTA).

## 2. Owner-side evidence pack (unchanged from the re-audit)

MFA factor + privileged groups (FM-ST-05); post-reset session revocation policy (FM-ST-06); "subscribe" scope definition (FM-ST-08); production sender domain + SMTP + SPF/DKIM/DMARC + bounce/rate evidence (FM-ST-12); extended k6 staging load run with recorded metrics (FM-ST-14); browser screenshot/VLM/accessibility pass against approved reference images (re-audit §7 limitation); plus the earlier HARNESS owner-side gates (quay.io login or stand-in decision, local harness evidence pack) and FIN-CP02 owner items.
