# Fontmarket — Storefront Workflow REA Audit

**Date:** 2026-12-26  
**Repository:** `aqrorder-spec/fontmarket`  
**Branch:** `main`  
**Audited HEAD:** `39577c5e6a91200d2207ebd41ba978315cc882f5`  
**Audit mode:** Read-only repository / business-flow / security / QA review  
**Decision:** **HOLD storefront checkpoint** — critical buyer journey and identity findings remain open.

---

## 1. Executive summary

The repository has substantial backend workflow coverage: public catalog visibility, search, curated collections, authenticated cart and checkout, buyer wishlists/reviews, registration/login, verification/reset tokens, transactional notification dispatch, CSRF, and route-level throttling.

However, several important user journeys are not complete end-to-end at the storefront boundary:

1. `/` still renders the stock CodeIgniter welcome page, not the Fontmarket storefront.
2. Product detail pages show font information and license prices but expose no add-to-cart form or wishlist action. The cart POST endpoint exists, but the buyer-facing product page does not connect to it.
3. Password reset has a race: password persistence occurs before the token's atomic consume operation. The token repository's atomic test does not test the full reset command under concurrency.
4. Email verification mutates account state on `GET /auth/verify`; automated email-link scanners/prefetchers can consume the one-time link before the user opens it.
5. MFA is only a policy seam. It is not enforced in login, and the default required-group list is empty.
6. The specimen preview selector is broken by a malformed HTML attribute.
7. Wishlist backend routes and tests exist, but the product page has no add-to-wishlist entry point.
8. No newsletter/subscribe workflow, route, or test was found in the current repository tree.
9. The default sender is `no-reply@fontmarket.invalid`; real SMTP delivery remains an owner-side staging proof.
10. Audit matrices and the SDD ledger still describe Engagement as an inert post-MVP placeholder, despite ADR-0026 and the active implementation.

The current audit is source-level. It is **not** a browser-completed UX audit: screenshots, VLM review, accessibility interaction testing, and reference-image comparison were not performed because a valid browser capture path and reference image were not available in this run.

---

## 2. REA workflow map

| Workflow | Route / entry point | Main implementation | Current assessment |
|---|---|---|---|
| Storefront home | `GET /` | `App\Controllers\Home::index()` | **Broken product entry point** — stock CI4 welcome page |
| Catalog listing | `GET /catalog/products` | `PublicCatalogController::index()` → `PublicCatalogQuery` | Backend and published-only visibility are present |
| Product detail | `GET /catalog/products/{slug}` | `PublicCatalogController::show()` → detail ViewModel | Detail renders; **no purchase/wishlist CTA** |
| Search | `GET /search`, `GET /search/suggest` | `SearchController` → FULLTEXT query | Backend and feature coverage present |
| Curated collections | `GET /catalog/collections[/{slug}]` | `PublicCollectionsController` → `CollectionsQuery` | Public read path and published-only members present |
| Cart | `GET /cart`, POST item/update/remove/clear | `CartController` → Cart commands/read query | Authenticated-only; ownership and server-side price resolution present |
| Checkout | POST `/checkout/sessions`, confirm/coupon/abandon; GET landing/return | `CheckoutController` → `InitiateCheckout` / `ConfirmCheckout` | Authenticated-only; confirmation and provider preflight present |
| Wishlist manager | `GET/POST /account/wishlists` | `WishlistController` → Engagement commands/query | Backend present; add-product UI path missing |
| Public wishlist | `GET /wishlists/{id}` | `WishlistController::view()` | Private-by-default, 404 for unauthorized private reads |
| Reviews | `GET/POST /catalog/products/{slug}/reviews` | `ReviewController` → review commands/query | Eligibility/moderation backend present |
| Register | `GET/POST /auth/register` | `RegisterController` → `RegisterUser` + verification command | Validation, throttling and generic failure present |
| Login/logout | `GET/POST /auth/login`, `POST /logout` | `LoginController`, `LogoutController`, Shield seam | Generic credential failure and rate limit present; MFA not enforced |
| Verify email | `GET /auth/verify?token=...` | `VerifyEmailController` → `VerifyEmail` | **GET consumes token; prefetch risk** |
| Forgot/reset password | `GET/POST /auth/forgot`, `GET/POST /auth/reset` | `RequestPasswordReset`, `ResetPassword` | Hashed token and generic response; concurrency and delivery gaps |
| Transactional email | Outbox events + direct security-email sends | `Notification` + `CiEmailSender` | Fake-transport CI coverage; real SMTP remains manual |
| Newsletter/subscribe | No route discovered | No subscriber module/table/command/test discovered | **Not implemented / scope decision required** |

### Main source paths

- [Root route](https://github.com/aqrorder-spec/fontmarket/blob/main/app/Config/Routes.php#L29)
- [Catalog routes](https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Catalog/Config/Routes.php#L30-L44)
- [Cart routes](https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Cart/Config/Routes.php#L33-L38)
- [Engagement routes](https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Engagement/Config/Routes.php#L50-L74)
- [Identity routes](https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Identity/Config/Routes.php#L20-L68)
- [Checkout routes](https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Checkout/Config/Routes.php#L37-L69)
- [Search routes](https://github.com/aqrorder-spec/fontmarket/blob/main/modules/Search/Config/Routes.php#L38-L40)

---

## 3. Findings

### FM-ST-01 — Root URL is still the stock CodeIgniter welcome page

**Severity:** P1 — storefront entry point  
**Evidence:**
- `app/Config/Routes.php` maps `/` to `App\Controllers\Home::index()`.
- `app/Controllers/Home.php` returns `view('welcome_message')`.
- `app/Views/welcome_message.php` is the stock “Welcome to CodeIgniter 4!” page.

**Impact:** A visitor entering the canonical domain does not reach the Fontmarket catalog or a marketplace landing page. The maintenance filter does not change the normal route target when maintenance mode is off.

**Acceptance:** `/` renders the actual Fontmarket storefront; links to catalog, search, collections, account, and cart resolve; guest state is correct; no framework welcome content remains.

### FM-ST-02 — Product detail has no add-to-cart/purchase action

**Severity:** P1 — core conversion path  
**Evidence:**
- `CartController::addItem()` expects `product_slug`, `license_option_id`, and `quantity`.
- `POST /cart/items` is registered and session-protected.
- `app/Views/storefront/catalog/detail.php` renders product information, specimen, metadata, license options, description, story, usage notes, and related products, then ends the page. There is no form posting to the cart route and no wishlist action.

**Impact:** The backend supports adding items, but the public product detail UI does not provide the buyer with the action needed to start a purchase. The cart workflow is therefore disconnected from the main discovery surface.

**Acceptance:** A published product with purchasable license options displays a CSRF-protected add-to-cart form; only identifiers and quantity are submitted; no client-supplied price is trusted; unavailable/unpriced options cannot be submitted; success routes to cart or gives a clear next action.

### FM-ST-03 — Password reset has a race between password update and token consumption

**Severity:** P1 — identity correctness/security  
**Evidence:**
- `ResetPassword::handle()` reads and validates the token.
- It calls `ShieldUserRepository::changePassword()` **before** calling `IdentityTokenRepositoryInterface::markConsumed()`.
- `markConsumed()` is an atomic conditional update (`consumed_at IS NULL`).
- `tests/integration/Modules/Identity/IdentityTokenAtomicConsumptionTest.php` tests two sequential calls to `markConsumed()`; it does not execute two concurrent `ResetPassword::handle()` operations.

**Race outcome:** Two requests can both read the same token as unused and both persist different new passwords. One request then wins token consumption and returns success, while the other returns false. Depending on write ordering, the final password may be the password from the request that reported failure.

**Acceptance:** Token validation/claim, password update, consumption, and audit are one serialized/transactional operation. A true concurrent integration test must prove exactly one reset succeeds and the final password matches the successful request. A failed password persistence must leave a safely retryable state.

### FM-ST-04 — Email verification consumes a token on GET

**Severity:** P1 — verification integrity  
**Evidence:**
- Route is `GET /auth/verify`.
- `VerifyEmailController::verify()` reads the token from the query string and immediately calls `VerifyEmail::handle()`.
- `VerifyEmail::handle()` consumes the token and updates `email_verified_at`.

**Impact:** Email security gateways and link-preview systems may prefetch links. A GET request can therefore verify the account and consume the single-use token without the user intentionally opening/confirming the page.

**Acceptance:** GET displays a confirmation page without changing state; a deliberate POST consumes the token. Add a regression test proving GET/prefetch does not consume the token and POST is single-use and expiry-safe.

### FM-ST-05 — MFA policy is not enforced in the login path

**Severity:** P1 owner-gated security decision  
**Evidence:**
- `MfaPolicy` documents that the login enforcement point is not implemented.
- The default required group list is empty.
- `LoginController` documents the MFA check as “not implemented”.
- `app/Config/Auth.php` does not configure a Shield login 2FA action.

**Impact:** A policy unit test does not provide MFA protection. Privileged accounts can authenticate through the ordinary password flow unless an external control is applied.

**Disposition:** The PRD treats MFA as SHOULD and the mechanism is an owner decision. Do not silently invent a mechanism. Record the chosen factor/provider and privileged groups, then implement enforcement before promoting the privileged-account security gate.

### FM-ST-06 — Password reset does not invalidate other active sessions

**Severity:** P1 owner-gated security hardening  
**Evidence:** `ResetPassword.php` explicitly documents that other sessions are not invalidated by this MVP.

**Impact:** If an account is compromised and its password is reset, a previously authenticated attacker session may remain active.

**Acceptance:** Decide policy with the owner; preferred secure posture is revoke other sessions/remember-me tokens after a successful password reset, with tests for old-session rejection and the current reset flow.

### FM-ST-07 — Wishlist can be managed but product-to-wishlist UX is disconnected

**Severity:** P2 — engagement workflow  
**Evidence:**
- Wishlist routes and commands support create, add, remove, visibility, and public view.
- `WishlistFlowTest` covers private default, add, unpublished-product refusal, IDOR, private 404, public read, visibility switch, and remove.
- `app/Views/account/wishlists.php` says the storefront product page links into the add-by-product flow.
- The current product detail template contains no wishlist link or add form.

**Impact:** The backend is implemented, but the user cannot discover a working add-to-wishlist action from the product page. The account manager can create lists without a practical storefront entry point for products.

**Acceptance:** Add a product-level “Save to wishlist” action. Handle unauthenticated users predictably, allow selection among owned lists, enforce ownership server-side, and test the rendered form plus the command path.

### FM-ST-08 — Newsletter/subscribe workflow is absent

**Severity:** P2 — scope/product decision  
**Evidence:** No newsletter/subscriber route, controller, command, persistence table, email-consent policy, or feature test was found in the current `main` tree. The current Engagement scope is reviews and wishlists; social follow surfaces are explicitly deferred.

**Disposition:** Clarify what “subscribe” means before implementation:
- newsletter / marketing email opt-in,
- creator/store follow,
- product/collection update alerts,
- paid subscription plan.

These are different consent, billing, and notification workflows. Do not reuse “follow” or the transactional outbox as an implicit substitute.

### FM-ST-09 — Specimen preview HTML attribute is malformed

**Severity:** P2 — product interaction  
**Evidence:**
- `app/Views/storefront/catalog/detail.php` emits `data-fm-specimen-preview"` (extra trailing quote).
- `resources/js/specimen.js` queries `[data-fm-specimen-preview]`.
- HTML parser inspection interprets the emitted attribute name as `data-fm-specimen-preview"` rather than `data-fm-specimen-preview`.

**Impact:** The JS exits when it cannot find the preview node, so text/size/line-height/alignment interactions do not update the specimen as intended.

**Acceptance:** Correct the attribute and add a rendered-markup/browser regression test that verifies each control updates the preview and the analytics beacon remains best-effort.

### FM-ST-10 — Password-reset email ignores a transport rejection (`false`)

**Severity:** P2 — account recovery reliability  
**Evidence:** `EmailSenderInterface::send()` returns `bool`. `RequestPasswordReset::handle()` calls `send()` inside a try/catch but does not inspect the returned boolean. A false return is not an exception, so this path is not logged as a rejected delivery. `RequestEmailVerification` does inspect the boolean and audits `delivered`.

**Impact:** The UI correctly avoids account enumeration, but operationally a failed reset-email transport may be invisible to logs/attempt records. The token is issued even when delivery is rejected.

**Acceptance:** Record `sent/failed` outcome without exposing account existence; retain generic client response; provide safe retry/resend behavior and alertable delivery metrics.

### FM-ST-11 — Shared CI4 email service is not cleared before reuse

**Severity:** P2 — email transport hardening  
**Evidence:** `CiEmailSender::send()` obtains the shared `service('email')`, sets To/Subject/Message/MailType, then sends; it does not call `clear()` before reusing the service.

**Context:** Context7's CodeIgniter 4 email documentation describes `clear()` as the reset mechanism for email variables when sending in a loop. The current sender comment claims no state leaks, but the implementation does not explicitly clear all prior email state.

**Acceptance:** Clear the service before configuring each message and test consecutive sends with different recipients and optional headers/attachments to prove no state crosses messages.

### FM-ST-12 — Default sender is a placeholder; real SMTP remains owner-gated

**Severity:** P1 release gate / operational  
**Evidence:**
- `app/Config/Email.php` defaults to `no-reply@fontmarket.invalid`.
- `env.example` also uses `no-reply@fontmarket.invalid` and leaves SMTP host/user/password blank.
- The flow acceptance matrix records real SMTP deliverability as `MANUAL-REQUIRED`.

**Impact:** The repository defaults are not a production sender identity or deliverability configuration. Environment overrides are supported by CI4 when the config properties have defaults, but deployment must explicitly set a verified sender domain, SMTP host, credentials, TLS, and DNS authentication.

**Acceptance:** Owner verifies SPF, DKIM, DMARC, envelope/from alignment, bounce handling, provider rate limits, and real delivery for verification, reset, receipt, payment, and payout templates. Add a production boot/configuration guard against `.invalid` sender and missing SMTP settings.

### FM-ST-13 — Engagement status is inconsistent across source and audit documents

**Severity:** P2 — audit traceability / release governance  
**Evidence:**
- ADR-0026 is ACCEPTED and explicitly activates reviews and wishlists.
- Engagement implementation, routes, migrations, and feature tests exist.
- `docs/audit/MODULE-FLOW-ACCEPTANCE.csv` still says Engagement is N/A post-MVP with no code.
- `docs/audit/flow/FLOW-TEST-MATRIX.csv` still says wishlist/reviews are inert placeholders.
- `docs/SDD_LEDGER.md` and `docs/MEMORY.md` retain the earlier “Engagement inert placeholder” disposition.

**Impact:** The release/audit dashboard understates implemented functionality and omits the current acceptance evidence. This can cause incorrect checkpoint decisions and duplicate work.

**Acceptance:** Reconcile the SDD ledger, memory/progress, module-flow acceptance CSV, and flow test matrix against ADR-0026 and the current code/tests. Preserve history but mark the old disposition superseded.

### FM-ST-14 — Load testing is catalog-only and staging evidence is absent

**Severity:** P2 — production-readiness evidence  
**Evidence:**
- `scripts/load/k6-catalog.js` exercises catalog listing, a fixed product detail slug, search, and collections.
- Thresholds are `http_req_failed < 1%` and p95 under 500 ms.
- Existing CI has render-path query-budget and EXPLAIN tests.
- The k6 script does not exercise login/register, cart mutation, wishlist, checkout, payment return, or reset/verification email.
- The load script is a scaffold; no owner-run staging result is included in the inspected audit evidence.

**Acceptance:** Add authenticated session journeys and realistic test data for cart/checkout, plus rate-limited auth and wishlist scenarios. Run k6 on staging/MySQL 8.4 and record VUs, duration, p50/p95/p99, error rate, DB saturation, query count, cache hit rate, and worker/email queue depth.

---

## 4. What is already working well in source and test coverage

- Public catalog query and collection read paths are documented as published-only; feature tests cover public visibility.
- Dynamic product detail output is consistently escaped with `esc()`.
- Search has separate result and suggestion routes plus sanitization/filter tests.
- Cart routes are session-protected; user ownership is derived from `ActorContext`, not request input.
- Cart schema stores identifiers and quantity, not client-controlled price values; prices are resolved server-side.
- Checkout is authenticated-only under DEC-009; provider/currency preflight exists before order placement for unsupported routes.
- Wishlist visibility defaults private; owner-only mutations and private-list 404 behavior are tested.
- Wishlist items have a unique `(wishlist_id, product_id)` constraint.
- Email verification/reset tokens are stored as SHA-256 hashes, not raw token values; token hashes are unique and TTL policy is explicit.
- Login/register/forgot/reset/resend and checkout-confirm POST routes have rate-limit filters; CSRF is global except signed server-to-server webhooks.
- Notification dispatch records sent/failed/skipped attempts for outbox-driven email events.
- No migration changes were made in this audit.

---

## 5. PK / FK / index / migration property audit

This is a read-only schema review; no migration was changed.

| Table / migration | PK | FK / type check | Unique/index | Down migration |
|---|---|---|---|---|
| `identity_tokens` | BIGINT unsigned `id` | `user_id` INT(11) unsigned → `users.id`; documented Shield pair type; CASCADE | UNIQUE `token_hash`; index `(user_id, purpose)` | Drops `identity_tokens` |
| `user_profiles` | BIGINT unsigned `id` | `user_id` INT(11) unsigned → `users.id`; CASCADE | UNIQUE `user_id` | Drops `user_profiles` |
| `wishlists` | BIGINT unsigned `id` | `owner_id` INT(11) unsigned → `users.id`; RESTRICT | index `(owner_id, id)` | Drops child then parent |
| `wishlist_items` | BIGINT unsigned `id` | `wishlist_id` BIGINT unsigned → `wishlists.id`; `product_id` BIGINT unsigned → `products.id`; RESTRICT | UNIQUE `(wishlist_id, product_id)` | Drops child before `wishlists` |
| `reviews` | BIGINT unsigned `id` | `product_id` BIGINT unsigned → `products.id`; `buyer_id` and `moderated_by` INT(11) unsigned → `users.id`; RESTRICT | UNIQUE `(buyer_id, product_id)`; indexes `(product_id, status)`, `(status, id)` | Drops `reviews` |
| `carts` | BIGINT unsigned `id` | `user_id` INT(11) unsigned → `users.id` | UNIQUE `user_id` | Drops child then parent |
| `cart_items` | BIGINT unsigned `id` | `cart_id`, `product_id`, `license_option_id` BIGINT unsigned to owning tables | UNIQUE `(cart_id, product_id, license_option_id)` plus cart access index | Drops child before parent |
| `collections` | BIGINT unsigned `id` | No owner FK; platform-curated table | UNIQUE `slug`; index `is_visible` | Drops map then collection |
| `collection_products` | BIGINT unsigned `id` | `collection_id`, `product_id` BIGINT unsigned | UNIQUE `(collection_id, product_id)`; index `(collection_id, sort_order)` | Drops before `collections` |

**Schema observations:**
- The reviewed PK/FK pair types are internally consistent with the documented `users.id` INT unsigned and product/catalog BIGINT unsigned conventions.
- Wishlist, cart, and collection mapping tables have the expected duplicate-prevention unique keys.
- `identity_tokens` enforces unique token hashes but does not have a database-level “one pending token per user/purpose” constraint. The single-active-token invariant relies on `deletePending()` followed by insert; concurrent issuance should be tested and serialized.
- The current `identity_tokens` unique/index definitions do not replace the need for transaction/locking in the password-reset command.
- `down()` order for the inspected multi-table migrations removes dependent tables before parent tables.

---

## 6. Test/evidence status

### Existing automated coverage found

- `tests/feature/Modules/Catalog/PublicCatalogVisibilityTest.php`
- `tests/feature/Modules/Catalog/CollectionsPageTest.php`
- `tests/feature/Modules/Catalog/SpecimenInteractionTest.php`
- `tests/feature/Modules/Search/SearchResultsPageTest.php`
- `tests/feature/Modules/Cart/CartAccessTest.php`
- `tests/feature/Modules/Checkout/CheckoutAccessTest.php`
- `tests/feature/Modules/Checkout/CheckoutConfirmPaymentRouteTest.php`
- `tests/feature/Modules/Engagement/WishlistFlowTest.php`
- `tests/feature/Modules/Identity/RegisterLoginFlowTest.php`
- `tests/feature/Modules/Identity/EmailVerificationFlowTest.php`
- `tests/feature/Modules/Identity/ResetPasswordFlowTest.php`
- `tests/integration/Modules/Identity/IdentityTokenAtomicConsumptionTest.php`
- `tests/feature/Modules/Notification/TemplateAdminAccessTest.php`
- `tests/unit/Modules/Notification/OutboxProcessorTest.php`

### CI snapshot

- HARN-08 code commit `c75706e` had CI run `51836378349` **SUCCESS**.
- Current `main` HEAD is docs-only HARN-08 closure commit `39577c5`; its push CI run `51837388804` was **IN_PROGRESS** at audit time.
- CI success is not equivalent to a browser flow audit or real SMTP/production-provider proof.
- The existing CI evidence includes test doubles/fakes for email and external providers; real SMTP delivery remains `MANUAL-REQUIRED`.

---

## 7. Required skills and evidence limitations

| Required capability | Audit status |
|---|---|
| REA repository/workflow mapping | Performed for storefront, catalog, search, cart, checkout, identity, engagement, notification |
| Superpowers pipeline | Spec, plan, and SDD-ledger actions are recorded in this report |
| Context7 | Used for CI4 email-service reset semantics and Shield 1.2 MFA documentation |
| GitHub source fetch / webfetch equivalent | Used to inspect current `main` source, tree, migrations, tests, commits, and CI |
| frontend-design skill | Not present in the installed skill catalog in this session |
| VLM visual audit | Blocked: no valid browser capture/screenshot evidence in this run |
| Scale/measurement | Static review of k6 and CI query/EXPLAIN tests; no new staging load run |
| Reference-image comparison | Not performed: no current reference image was supplied/available |
| Migration PK/FK property audit | Performed read-only for the inspected identity/cart/wishlist/collection tables |

The Product Design audit skill requires screenshots captured during the current run. Since no valid browser capture route was available, this report does not claim visual UX/accessibility completion. A later visual pass must capture actual storefront states before making screenshot-based claims.

---

## 8. Superpowers pipeline — remediation spec and plan

### Spec: `FM-STOREFRONT-IDENTITY-AND-CONVERSION-REMEDIATION`

**Goal:** Make the buyer's storefront journey complete, deterministic, secure, and observable from landing page to product selection, cart, checkout, account verification, and recovery.

**Non-goals:** No guest checkout policy change; no payment-provider/currency policy invention; no newsletter/creator-follow implementation until the owner defines the intended subscription product; no real SMTP credentials in source control.

**Acceptance gates:**
1. Root route resolves to the actual storefront.
2. Product detail exposes a server-validated purchase action.
3. Wishlist can be populated from product detail with owner-scoped operations.
4. Password reset is serialized end-to-end and tested with real concurrent database operations.
5. Email verification GET is side-effect-free; POST performs token consumption.
6. MFA mechanism/groups and session revocation policy are owner-decided and implemented or explicitly accepted as a release risk.
7. Email sender configuration is production-valid and delivery rejection is observable.
8. Specimen JS works against rendered HTML.
9. Subscriber/newsletter scope is explicitly decided.
10. Flow acceptance matrix, SDD ledger, and project memory match the active code.

### Plan

**Batch A — Identity correctness (P1)**
- Write test-first spec for concurrent password reset.
- Add real concurrent test using separate DB connections/processes or the repository's established MySQL concurrency harness.
- Introduce transaction/locking/atomic token-claim semantics without consuming a token on a password persistence failure.
- Change email verification to confirmation GET + deliberate POST.
- Add session-revocation policy test and owner decision.

**Batch B — Conversion surface (P1)**
- Add add-to-cart form to product detail.
- Validate the selected license option belongs to the displayed product.
- Keep price calculation server-side and preserve CSRF.
- Add integration test from product detail form → cart row → checkout initiation.
- Replace root welcome route with the actual storefront home.

**Batch C — Engagement UX (P2)**
- Add product-to-wishlist form and list selection.
- Test guest redirect, owned list selection, foreign-list IDOR, duplicate item, unpublished product, and public/private transition.
- Fix specimen HTML attribute and add browser interaction regression.

**Batch D — Email operations (P1/P2)**
- Validate sender/SMTP production configuration at boot.
- Clear shared CI4 email state before each send.
- Persist/observe reset-email false-return outcomes without account enumeration.
- Verify SPF/DKIM/DMARC, bounces, complaints, retry and resend behavior on staging.

**Batch E — Scope and evidence reconciliation**
- Owner decides newsletter/subscribe semantics.
- Reconcile ADR-0026, SDD ledger, `MODULE-FLOW-ACCEPTANCE.csv`, `FLOW-TEST-MATRIX.csv`, MEMORY and PROGRESS.
- Extend k6 beyond catalog to auth/cart/checkout/wishlist with staging evidence.
- Run browser screenshot/VLM/accessibility audit and compare to the approved reference images.

### Proposed SDD ledger entries

| ID | Decision / issue | Status |
|---|---|---|
| `AUD-ST-01` | Root route and product-detail purchase CTA are required for storefront conversion | OPEN |
| `AUD-ST-02` | Password reset must serialize password update and token consumption | OPEN — P1 |
| `AUD-ST-03` | Email verification must not consume tokens on GET | OPEN — P1 |
| `AUD-ST-04` | Privileged MFA mechanism/groups and password-reset session revocation | OWNER DECISION |
| `AUD-ST-05` | Product-to-wishlist UI path must be implemented | OPEN |
| `AUD-ST-06` | Newsletter/subscribe product semantics | OWNER DECISION |
| `AUD-ST-07` | Production sender domain/SMTP provider and deliverability evidence | OWNER GATE |
| `AUD-ST-08` | Engagement audit matrices and project memory must be reconciled with ADR-0026 | OPEN |
| `AUD-ST-09` | Storefront performance and visual evidence | OWNER/STAGING GATE |

---

## 9. Checkpoint decision

**Do not mark the storefront workflow checkpoint ready yet.**

Minimum blockers before a buyer-flow checkpoint:
- FM-ST-02 product detail → cart entry point.
- FM-ST-03 password reset race.
- FM-ST-04 GET verification side effect.
- FM-ST-01 root storefront landing.
- FM-ST-09 specimen interaction regression.
- FM-ST-12 real sender/SMTP configuration and delivery proof.

Owner decisions remain separate:
- MFA factor and privileged groups.
- Session revocation after password reset.
- Meaning/scope of “subscribe”.
- Real SMTP provider and sender domain.

No source files were changed. No migrations were changed. No commit or push was made.

**Recommended next batch:** execute Batch A (password-reset concurrency + email-verification GET/POST) test-first, then Batch B (product detail purchase CTA + root storefront). Request PAT only after an implementation batch is complete and a push is explicitly wanted; do not paste a PAT into chat.
