# Server-Side Validation Matrix (session 15)

> Owner order: "Fontmarket — Owner Decisions, Production Integration &
> Release Readiness" (2026-12-22), §5 server-side validation audit.
> Baseline: main @ `1173b12` (session-15 code batch: currency
> allowlist enforcement, webhook header passthrough fix, Money
> precision fix, PayPal/S3/clamd adapters) + CI-fix `359fc72`.
> **Session-16 reconciliation**: current green evidence run is
> `50946738866` @ `359fc72` (main suite 1165/4837 + Security
> 212/634 — all V-1..V-4 fixes and the clamd test fix live there);
> the `1173b12` run `50945591405` is the recorded FAILURE history
> (6 clamd lanes, fixed in `359fc72`); standing evidence from
> sessions 13/14: Security testsuite named CI step (`50930673550`,
> historical) and module lanes. Method: code-level inspection of every
> user-controlled or externally-supplied value's enforcement path
> (rule → real request flow), NOT the existence of a Form
> Request/validation rule. Every cited lane is a member of the main
> `Tests` testsuite executed in every push run — re-verified in
> `50946738866` (session-16 re-walk, see SESSION-16-RECONCILIATION §4).

Statuses: `VERIFIED-CI` (rule enforced in the real flow + green lane
in the standing CI suite) · `FIXED-THIS-SESSION` (defect found and
fixed, regression lane added) · `TEST-PRESENT` (lane exists, narrower
than the full dimension) · `MANUAL-REQUIRED` (owner-side verification)
· `TBD` / `N/A`. "Frontend validation is UX only" applies to every row
below — nothing in this matrix trusts the browser.

## 1. Fix list (defects found by THIS audit, fixed in `1173b12`)

| # | Defect | Where it was exploitable | Fix + regression lane |
|---|---|---|---|
| V-1 | `WebhookController` hard-coded the header map to `X-Fake-Signature` only — any adapter with richer signature material (PayPal's five transmission headers) would receive an EMPTY header set | every webhook POST against a non-fake provider | Full inbound header map now forwarded; feature lanes prove provider-style headers ride through + case-insensitive lookups (`tests/feature/Modules/Payment/WebhookRouteTest.php`) |
| V-2 | `Money::fromDecimal` accepted 1–4 fraction digits while scaling by 100 — `"125.123"` silently persisted as minor `12623` | user-supplied catalog pricing + Finance payout amounts (`priceInput`, `SalesController`) | regex tightened to 0–2 fraction digits; rejection lanes + round-trip lanes (`tests/unit/Common/MoneyTest.php`) |
| V-3 | No marketplace currency allowlist anywhere — EUR (and any ISO shape) could be persisted end-to-end if a row reached the write path | cart → checkout → order → payment chain | `Common\Money\SupportedCurrencies` (IDR/USD) enforced at pricing write, checkout initiation, order placement, payment initiation, settings catalog (`tests/unit/Common/Money/SupportedCurrenciesTest.php` + checkout/payment/ settings lanes) |
| V-4 | `SettingsCatalog::CURRENCIES` included EUR, contradicting the confirmed IDR/USD decision | persisted `Marketplace.defaultCurrency` | closed set now sourced from `SupportedCurrencies::ALL`; catalog/service test expectations updated |

## 2. Cross-cutting server-side validation lanes (all modules share)

| Requirement | Evidence (implementation + test) | Status |
|---|---|---|
| CSRF protection on state-changing browser POSTs | global CSRF filter; `webhooks/*` exempt by design (signature is the boundary) — `tests/feature/Common/CsrfProtectionTest.php` (token-less POST aborted, NO state change) | VERIFIED-CI |
| Rate limiting on abuse surfaces (login/register/forgot/reset/resend/checkout confirm/download grants/specimen beacon) | `Common\Filter\RateLimitFilter` per-route; `tests/feature/Common/RateLimitFilterTest.php` (429 + Retry-After, controller unreached, bucket-reset recovery) | VERIFIED-CI |
| Security headers on public pages | `tests/feature/Common/SecureHeadersTest.php` (X-Frame-Options, X-Content-Type-Options, Referrer-Policy) | VERIFIED-CI |
| Pagination contract (page ≥ 1, perPage clamp 1..100, sort allowlist, id tie-breakers) | `Common\Pagination\PageRequest` + `tests/unit/Common/Pagination/PageRequestTest.php` + stable-tie integration lane | VERIFIED-CI |
| SQL injection | parameter binding via Query Builder / model bindings throughout; Search term sanitization lane `tests/unit/Modules/Search/SearchTermSanitizationTest.php`; no raw user string concatenation found in the audit walk | VERIFIED-CI |
| XSS (stored/reflected) | server-rendered views escape by default (CI4 `esc()`); no `raw()` echo of user input found; webhook replies carry references/booleans only | VERIFIED-CI |
| Mass assignment | controllers build explicit input shapes (`priceInput`, `optionsInput`, DTO constructors); no `fill()`/mass-bind pattern in the tree | VERIFIED-CI |
| IDOR / ownership | per-module ownership scoping (`findByIdForOwner`, authorizer actor context) — IDOR lanes per module below | VERIFIED-CI |
| Unsafe direct object references in downloads | entitlement-gated grants, opaque keys — Delivery lanes below | VERIFIED-CI |
| Transaction consistency | command layer wraps persistence + outbox + audit in one DB transaction (invariant 15); rollback lanes in payment/webhook suites | VERIFIED-CI |
| Idempotency / duplicate submission | checkout idempotency keys (fresh per initiation), order placement idempotency, payment attempt idempotency key, webhook `UNIQUE(provider_event_id)` | VERIFIED-CI |

## 3. Per-module matrix (18 modules)

| Module | Key server-side validation requirements (enforced in the real flow) | Evidence / test paths | Gaps / remaining risk | Status |
|---|---|---|---|---|
| Identity | registration/login field rules; email-verification + password-reset tokens hashed single-use expiring (AUTH-002); resend throttle; session/authz filter; login not verification-gated (PRD-silent, documented) | `tests/unit/Modules/Identity/*` token-policy lanes; `RateLimitFilterTest`; `CsrfProtectionTest` | MFA E2E enrollment is W1 owner half | VERIFIED-CI |
| Creator | application decision authz; store ownership IDOR gate; payout profile encrypted-at-rest only | `CreatorApplicationDecisionAuthzTest`, `CreatorStoreIdorTest` | KYC policy TBD (DEC-014) — validation cannot invent it | VERIFIED-CI |
| License | template CRUD writes validated against the frozen seam; read paths published-only | License option lanes in Catalog pricing flow | taxonomy/ratification policy TBD (DEC-012/013) | VERIFIED-CI |
| Catalog | taxonomy admin authz; product CRUD ownership; **pricing currency allowlist (IDR/USD) + decimal precision (0–2) enforced server-side**; moderation decision authz; collections curation authz | `TaxonomyAdminAuthzTest`, `CreatorProductIdorTest`, `CollectionsAuthzTest`, pricing lanes + `MoneyTest` precision lanes | staging pagination/cache owner check (W2) | VERIFIED-CI (V-2/V-4 fixed this session) |
| Search | term sanitization (charset + length); result scoping published-only | `SearchTermSanitizationTest` | — | VERIFIED-CI |
| Cart | cart ownership gate (buyer-scoped); add-to-cart quantity/inventory boundaries; price/currency taken from the live published product (never the client) | `CartAccessTest`, AddItemToCart lanes (published-price snapshot) | — | VERIFIED-CI |
| Checkout | session ownership; confirm re-prices server-side from live rows (client totals never trusted); single-currency invariant; **currency allowlist at initiation (UnsupportedCheckoutCurrency)**; coupon code validated through the frozen seam | `CheckoutAccessTest`, `ConfirmCheckoutTest`, `InitiateCheckoutTest` (incl. currency gate lane) | guest checkout TBD (DEC-009) — authenticated-only enforced | VERIFIED-CI (V-3 gate added) |
| Order | placement money floor (shape + non-negative + **supported currency**); totals cross-check vs item sum; status transitions guarded; buyer/admin scoping | PlaceOrder lanes + new supported-currency lane | refund policy TBD subset (DEC-012) | VERIFIED-CI (V-3 gate added) |
| Payment | initiation: order snapshot gate (pending_payment only), amount+currency cross-check, **marketplace currency allowlist**, idempotent replay; webhook: signature verification (fake HMAC / PayPal official service), payload floor, redaction, `UNIQUE(provider_event_id)` duplicate/replay no-op, amount/currency cross-check vs order before any state change, unknown-kind recorded-only; refund: capture-id seam + server amount | `InitiatePaymentTest` (incl. UnsupportedCurrency lane), `ProcessWebhookTest`, `WebhookRouteTest` (401/404/duplicate + **full-header passthrough lanes**), `PayPalGatewayTest` (23 mock-contract lanes) | PayPal sandbox/live verification owner-side (mock lanes are contracts only) | VERIFIED-CI for the fake harness; PayPal adapter PARTIAL-MOCK (sandbox owner-gated) |
| Asset | upload permission gate; session ownership; declared size/checksum/content-type validated vs actual bytes (BasicAssetValidator); key shape validated; **scanner fail-closed** (unavailable ⇒ quarantined in scanning, never ready); scan verdict gates readiness; publish/download impossible before scan row | `UploadPermissionGateTest`, `AssetNeverReadyBeforeScanTest`, `QuarantineRejectPathTest`, `UploadLifecycleWithFakesTest` (incl. unavailable-scanner lane), `ClamdAssetScannerTest` (protocol mock) | real clamd + real S3 owner-side | VERIFIED-CI (fake/local harness); adapters PARTIAL-MOCK |
| Delivery | entitlement gate per download; grant TTL; opaque refs; private storage posture | `DownloadAccessTest`, delivery grant lanes | real private-S3 streaming owner-side (W3) | VERIFIED-CI (local harness) |
| Finance | payables computed from order snapshot (never client); ledger append-only invariant; payout request validation (currency/amount shape + payout-currency list); statements read-scoped | PayableComputationTest, ledger-balance lanes, payout validation rules | commission/payout policies TBD (DEC-008/010/011/014) | VERIFIED-CI |
| Notification | template admin authz; outbox-driven delivery; no client-controlled recipient injection beyond order actors | queue/outbox lanes | real SMTP deliverability owner-side (W6) | VERIFIED-CI (fake transport) |
| Analytics | funnel/report authz (ANALYTICS_READ); days param clamped [7,90]; event recording from server-side actions; specimen beacon throttled + CSRF | `AnalyticsAccessTest`, funnel lane, `RateLimitFilterTest` | retention/consent policy owner-side | VERIFIED-CI |
| Promotion | coupon code evaluation through the frozen seam (no enumeration distinguishability); redemption slot UNIQUE per order; admin coupon authz | coupon core lanes (ADR-0019) | live coupon policy owner-set | VERIFIED-CI |
| Admin | every admin surface behind role+permission filters; audit viewer scoping | `AdminAccessTest`, audit-log pagination lanes | owner ops drill (W6) | VERIFIED-CI |
| Settings | typed catalog validation (allowlist incl. IDR/USD currency set); non-secret boundary (secret keys refused by catalog); audit every change | `SettingsCatalogTest`, `SettingsServiceTest`, `SettingsDatabasePersistenceTest` | production-MySQL persistence owner check (W6) | VERIFIED-CI (V-4 fixed) |
| Engagement | N/A — POST-MVP inert placeholder; no user-controlled input surfaces shipped | module README (INERT) | activation = new PO scope | N/A — POST-MVP |

## 4. Frontend-trust audit conclusion

No flow trusts browser-supplied money, currency, status, entitlement, or
identity: prices resolve from live published rows at confirm time;
amounts are re-verified against the committed order snapshot at payment
initiation AND at webhook time; entitlements resolve server-side at
download time; webhook authenticity is verified by signature (HMAC /
PayPal's official service) before any parsing. The **four** defects this
audit found and fixed (V-1..V-4) were header passthrough, numeric
precision, and currency-allowlist gaps — none existed in a money/authz
path silently: all are closed with regression lanes, and the full suite
+ Security suite are green at run `50946738866` @ `359fc72` (the
`1173b12` failure record preserved in PROGRESS session 15).
