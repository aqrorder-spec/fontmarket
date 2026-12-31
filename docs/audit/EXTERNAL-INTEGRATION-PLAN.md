# External Integration Plan (session 15; sessions 16–17 updates)
> **WO Phase 7 update (2026-12-31, WO §10.1 — evidence rebased; the plan's
> procedures unchanged):** the current code-carrying evidence basis is CI run
> `52839620894` @ `da47b6e56d99…` (the full step chain read first-hand
> through the Actions jobs API, including the CommerceE2E suite step) and the
> Browser Agent Smoke run `52839621043` at the same SHA. The drills below
> remain owner-side; the MOCK-CONTRACT tier vocabulary they rely on is now
> carried per-row in `MODULE-FLOW-ACCEPTANCE.csv` as
> `adapter_mode=mock_protocol` (never a provider-integration claim).
> `COMMERCE-E2E-EVIDENCE-REPORT.md` and `OWNER-PENDING-VERIFICATION-REGISTER.csv`
> are the current pointers.


> Owner order: "Fontmarket — Owner Decisions, Production Integration &
> Release Readiness" (2026-12-22). Confirmed decisions implemented
> here: **DEC-006 = PayPal** (ADR-0021), **storage = AWS S3 + local
> ClamAV** (ADR-0022/ADR-0023), **currencies = IDR/USD** (ADR-0024).
> Code baseline: session-15 batch `1173b12` + CI-fix `359fc72`;
> superseded by the session-19 code-carrying run `51044926139` @
> `dfad23a` (deep-audit repair pack — main suite 1204/5021 + Security
> 229/706 + the MySQL 8.4 concurrency suite 5/525; the settlement
> serialization protocol + schema uniques landed this session —
> webhook × reconcile settlement is now serialized and
> CI-concurrency-proven; the session-17 run was `50965150340` @
> `9d498ce` — 1186/4933 + Security 228/701; the session-16 baseline
> `50946738866` @ `359fc72` — 1165/4837 + Security 212/634). Session-16
> reconciliation note: implementation claims below re-verified against
> code that session (SESSION-16-RECONCILIATION §3). Session-17 note:
> the IDR consequences + owner IDR-flow steps below are refreshed to
> the pre-order refusal posture (ADR-0025).
>
> Evidence tiers used below (never blurred):
> - **MOCK-CONTRACT** — automated, in CI: adapter request/response
>   shapes proven against a scripted transport (PayPal fake transport;
>   S3 fake transport; clamd protocol server). Mock tests are LABELED
>   mock and never counted as provider integration.
> - **OWNER-SANDBOX** — owner executes with REAL sandbox credentials;
>   requires credentials + network the GitHub environment cannot
>   provide.
> - **OWNER-PRODUCTION** — owner executes on live credentials /
>   production infrastructure.
>
> GitHub-verifiable work is DONE for all three integrations; the
> remaining work is precisely the owner-side half below.

## 1. PayPal (DEC-006 closed; ADR-0021)

### Implemented (agent, GitHub-verifiable — MOCK-CONTRACT evidence)

- `PayPalPaymentGateway` over the frozen seam: Orders-v2 CAPTURE
  creation (server amounts, custom_id anchor, PayPal-Request-Id
  idempotency), statusFor reconciliation, captures refund, webhook
  verification through PayPal's official
  `/v1/notifications/verify-webhook-signature` service, OAuth2 token
  cache, cURL transport (TLS-verified, timeouts), sandbox default base
  URL, unconfigured-credentials fail-closed.
- Reconciliation capability is REAL-provider-capable since session-18:
  `payment_attempts.provider_reference` persists the gateway's own
  session reference at initiation (`InitiatePayment`), and the
  `payment:reconcile` sweep inquires `statusFor` by the STORED column
  (the legacy '?ref=' redirect parse remains only a fallback for rows
  written before the column existed) — first dedicated
  ReconcilePayments lanes ship with the batch.
- 23 mock-contract lanes: `tests/unit/Modules/Payment/PayPalGatewayTest.php`
  (create/status/refund/verify request shapes + response mappings +
  currency gate + token caching + redaction).
- Webhook route forwards the FULL header map (session-15 fix);
  duplicate/replay idempotency proven by the existing
  `UNIQUE(provider_event_id)` lanes.

### Currency capability — CHECKED, not assumed

PayPal's official REST currency list
(`https://developer.paypal.com/api/codes/currency`, page dated
2026-11-25, checked 2026-12-22) **supports USD and does NOT include
IDR**. Consequences (enforced in code, no invented policy):

- USD orders: PayPal route fully implemented; sandbox-verifiable.
- IDR orders: the capability is checked at the PRE-ORDER preflight —
  `ConfirmCheckout` consults `ProviderCapabilityQueryInterface`
  (session-17, ADR-0025) BEFORE placing the order, and the route is
  refused with `PaymentRouteRefused` (buyer-safe: names the currency,
  no order placed, nothing charged) — NO order row and NO provider
  call. The provider-side gate inside `createPayment` remains as the
  second belt. **TBD DEC-IDR-PAYMENT-ROUTE** (owner decision, options
  stated in ADR-0021 §3; never invented by the agent).
- Session-17 observable behavior (CI-proven by
  `CheckoutConfirmPaymentRouteTest`): the confirm of an IDR cart under
  `payment.provider=paypal` is refused BEFORE any order row exists —
  no order, no payment attempt, the checkout session stays
  `initiated` (retry-safe), and the buyer sees the currency-specific
  flash ("Payment in IDR is not available through the payment provider
  configured for this store. No order was placed and you have not
  been charged.") with the accurate reason in `writable/logs/` only.
  A misconfigured/unknown provider id is likewise refused pre-order
  ("The payment provider is not available for this store right
  now."). [Supersedes the session-16 flow audit's "order placed then
  payment refused" observation — F-1 remedied at the pre-order
  layer.]

### OWNER-SANDBOX steps (PayPal) — exact procedure

1. Create/collect PayPal REST app credentials in the **sandbox**:
   client id, client secret, and the **webhook id** (subscribe the
   webhook URL `https://<your-host>/webhooks/payments/paypal` for
   `PAYMENT.CAPTURE.COMPLETED`, `PAYMENT.CAPTURE.DENIED`,
   `PAYMENT.CAPTURE.REFUNDED`).
2. Set environment (values never in source control):
   `payment.provider=paypal`,
   `payment.paypal.clientId=…`, `payment.paypal.clientSecret=…`,
   `payment.paypal.webhookId=…`
   (base URL defaults to `https://api-m.sandbox.paypal.com`).
3. Run a sandbox checkout round-trip: place a USD order → initiate
   payment (approve link opens) → pay in the sandbox buyer window →
   confirm the order flips to `paid` via the webhook (watch
   `writable/logs/` for `[payment]` lines and check
   `payment_webhook_events`/`payment_transactions` rows).
4. Test webhook rejection: replay a webhook event with a tampered
   signature via the PayPal webhook simulator → expect
   HTTP 401 `PAYMENT_WEBHOOK_SIGNATURE_INVALID` + a forensics row with
   `signature_valid=0`.
5. Expected results: `200 {processed:true}` on genuine events; order
   `paid`; duplicates answer `200 {duplicate:true}` with no double
   effect.
6. Evidence to record: sandbox app id, webhook simulator runs, order
   number paid, the two webhook reply bodies, log excerpt — add to
   CHECKPOINTS.md owner section.

### OWNER-PRODUCTION steps (PayPal)

- Same procedure with live REST app credentials AND explicit
  `payment.paypal.apiBaseUrl=https://api-m.paypal.com`; verify one
  capture end-to-end + one refund; reconcile `payment:reconcile`
  output. PayPal-verified webhook id must be the LIVE app's webhook
  (sandbox ids do not verify live).

## 2. AWS S3 (ADR-0022)

### Implemented (MOCK-CONTRACT evidence)

- `S3SigV4Adapter` + pure-PHP `S3SigV4Signer` over the frozen
  `S3PresignedAdapterInterface`; SigV4 correctness =
  cross-implementation vector check (independent Python generator
  `scripts/gen_sigv4_vectors.py`; vector test asserts the exact
  signature hex; caught a real canonical-request defect on first
  run).
- All object operations signed (payload SHA-256); presigned URLs
  bound to key + method + content-type + TTL; 403 fail-closed;
  missing env fail-closed; selection via `asset.storageAdapter=s3`.

### OWNER steps (sandbox-equivalent bucket then production bucket)

1. Provision a PRIVATE bucket (Block Public Access ON; versioning per
   your policy) + an IAM principal restricted to that bucket
   (s3:PutObject/GetObject/ListBucket/DeleteObject on the bucket ARN).
2. Set environment: `asset.storageAdapter=s3`, `asset.s3.bucket=…`,
   `asset.s3.region=…`, `asset.s3.accessKeyId=…`,
   `asset.s3.secretAccessKey=…` (optional `asset.s3.endpoint`,
   `asset.s3.pathStyle` for S3-compatible gateways).
3. Upload drill: upload one font file through the creator flow →
   expect the quarantined object at the staging key in the bucket and
   the session advancing through the machine stages.
4. Failure drill: temporarily wrong secret key → expect
   `StorageAdapterException` on upload (fail-closed), no silent local
   fallback.
5. Delivery drill: purchase + download grant → presigned URL fetches
   the master file within TTL.
6. Evidence: bucket name (non-secret), IAM policy name, upload/log
   excerpts, one presigned download success.

## 3. Local antivirus — ClamAV clamd (ADR-0023)

### Implemented (protocol-level MOCK evidence)

- `ClamdAssetScanner` (INSTREAM protocol; clean/infected verdict
  mapping; every failure mode → `ScannerUnavailable` = scan not
  completed); pipeline lane proves an unavailable scanner leaves the
  upload quarantined in `scanning` — never ready, never publishable,
  retryable.
- Fake clamd protocol server lanes: clean → PASSED; infected
  (Eicar-Test-Signature) → REJECTED; garbage / dropped / timeout /
  unreachable / missing file → fail-closed throws; byte-exact INSTREAM
  streaming asserted.

### OWNER steps (infrastructure requirement — cannot be verified via GitHub)

1. Provision ClamAV on the host (e.g. Debian/Ubuntu:
   `apt-get install clamav clamav-daemon`; enable + start `clamav-daemon`;
   confirm `systemctl status clamav-daemon` and the socket path
   (typically `/var/run/clamav/clamd.ctl`) or expose TCP 3310).
2. Set environment: `asset.scanner=clamd` +
   (`asset.clamd.socket=/var/run/clamav/clamd.ctl` OR
   `asset.clamd.host=127.0.0.1` + `asset.clamd.port=3310`) +
   `asset.clamd.timeoutSeconds=30`.
3. Clean-file drill: upload a clean font → scan row `verdict=passed`,
   session reaches ready.
4. Infected drill: upload the EICAR test file
   (https://secure.eicar.org/eicar.com.txt bytes) → expect
   `verdict=rejected` scan row + session rejected + the version never
   publishable; download attempt fails.
5. Outage drill: `systemctl stop clamav-daemon` → upload → expect the
   upload to stay quarantined in `scanning` (no error swallowed, no
   ready state); restart clamd → re-process the session → ready.
6. Evidence: `freshclam` log line (definitions current), the three
   drill outcomes + `asset_scan_results` rows, daemon supervision
   status.

## 4. Currencies — IDR / USD (ADR-0024)

### Implemented (CI evidence)

- Closed marketplace set `Common\Money\SupportedCurrencies` enforced at
  pricing/checkout/order/payment/settings write gates (lanes listed in
  SERVER-SIDE-VALIDATION-MATRIX.md); precision defect fixed
  (`Money::fromDecimal` rejects >2 fraction digits).
- Order currency preserved end-to-end; webhook amount/currency
  cross-check; payment amount must equal persisted order totals.

### OWNER verification steps

- IDR flow: price a product in IDR → cart → checkout → confirm
  REFUSED pre-order (no order row; buyer-safe flash; checkout session
  stays `initiated`) while DEC-IDR-PAYMENT-ROUTE is open (expected
  fail-closed behavior, not a bug — session-17 ADR-0025 posture).
- USD flow: full USD order → PayPal sandbox payment → webhook →
  `paid` (once §1 sandbox steps are done).
- Mismatch drill: tamper the amount in a signed webhook replay →
  expect `processed:false`, no state change (lane already proves the
  unit-level behavior; owner observes the HTTP reply).

## 5. Boundary register (what CANNOT be verified from GitHub)

| Item | Why | Required infra/credential | Owner procedure | Expected result | Evidence to record |
|---|---|---|---|---|---|
| PayPal sandbox checkout | network + sandbox app creds | `payment.paypal.*` (sandbox) | §1 OWNER-SANDBOX 1–5 | order paid via webhook | sandbox app id + webhook replies + order number |
| PayPal webhook authenticity end-to-end | real PayPal-signed webhook | sandbox webhook id | webhook simulator tamper drill | 401 + forensics row | reply body + log line |
| PayPal live | live creds + explicit live base URL | live app + webhook id | §1 OWNER-PRODUCTION | one live capture + refund | transaction ids |
| S3 upload/copy/presign | real bucket + IAM | `asset.s3.*` | §2 drills 3–5 | objects under staging/final keys; presigned download works | bucket + IAM names + log excerpts |
| ClamAV scanning | clamd daemon on the host | clamav install + socket | §3 drills 3–5 | passed/rejected/outage-quarantine behaviors | `asset_scan_results` rows + freshclam log |
| IDR payment route | business decision (provider capability) | none — PO decision | ratify DEC-IDR-PAYMENT-ROUTE | decision recorded in SDD ledger | owner statement in CHECKPOINTS.md |

The agent never claims any of the above without the recorded owner
evidence; conversely, none of the above blocks the GitHub-verifiable
halves, which are complete and green in CI.
