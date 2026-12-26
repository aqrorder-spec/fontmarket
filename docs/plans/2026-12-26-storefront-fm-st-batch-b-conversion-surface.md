# STOREFRONT Batch B Remediation Plan — Conversion Surface: Root Storefront Landing + Product-Detail Purchase CTA

- **Date:** 2026-12-26 (Asia/Jakarta)
- **Source findings:** `FONTMARKET-STOREFRONT-REAUDIT-2026-12-26-v1.md` (FM-ST-01 P1, FM-ST-02 P1) — the storefront re-audit HOLD decision; imported verbatim into `docs/audit/STOREFRONT/` at Batch A.
- **Baseline:** re-audit audited HEAD `39577c5`; this batch's working baseline is `8f014cb` / CI [51938527344](https://github.com/aqrorder-spec/fontmarket/actions/runs/51938527344) SUCCESS (Tests 1853/8407, MysqlConcurrency 36/2280 zero skips, migrations:gate PASSED). `git diff --stat 39577c5..8f014cb -- app/Config/Routes.php app/Controllers app/Views modules/Catalog modules/Cart` is EMPTY on the home/detail surfaces — both re-audit claims re-verified first-hand at HEAD (Batch A touched only Identity/Notification surfaces).
- **Pipeline:** superpowers (spec → plan → TDD red/green via CI — PHP unavailable in the sandbox → GitHub Actions is the only executor; audit-first, no source changes outside this batch).

## 1. Spec (the safety invariants)

**INV FM-ST-01-ROOT-STOREFRONT:** `GET /` renders the actual Fontmarket storefront — the same published-products listing `PublicCatalogController::index()` serves at `/catalog/products` (guests included; CAT-007 published-only reads unchanged) — and NO framework welcome content remains anywhere in the codebase (the `Home` controller and `welcome_message` view are deleted; the route registration moves out of the central aggregator's "temporary welcome page" comment block). The storefront's public layout carries the acceptance link set — catalog, search, collections, account, cart — and every target RESOLVES (public surfaces 200; session-gated surfaces redirect to login; never 404). The maintenance gate keeps covering the root (the existing `''` URI pattern in `app/Config/Filters.php`), so maintenance mode still replaces the root with the maintenance page.

**INV FM-ST-02-DETAIL-PURCHASE-CTA:** the published product detail with purchasable license options renders ONE CSRF-protected add-to-cart form (`method="post"`, `action="/cart/items"`) that submits ONLY identifiers + quantity — hidden `product_slug`, radio `license_option_id`, number `quantity` — and NEVER a price field (prices stay server-rendered display text; `AddItemToCart` re-resolves the live price server-side). Unpriced options (`price_override` null AND product `price_amount_minor` null) render disabled and are not submittable; the `is_default` option is pre-selected. Submission routes through the UNCHANGED server-side validation chain: `CartController::addItem()` request rules → `AddItemToCart::handle()` (published product via `findPublishedBySlug`; active option scoped to THIS product via `findActiveOption($productId, $licenseOptionId)`; unpriced → `ProductNotPurchasable`; quantity bounds `CartRules::QUANTITY_MIN/MAX`; single-currency cart). A buyer submission lands a cart row and redirects to the cart (clear next action); a guest submission is redirected to login by the session filter; a foreign/mismatched option id is refused with NO row created.

## 2. REA (verified at `8f014cb` — the two re-audit source claims, first-hand)

1. **FM-ST-01 (P1) confirmed.** `app/Config/Routes.php:27-30` maps `/` to `\App\Controllers\Home::index` under the comment "Home (temporary welcome page; Catalog module replaces `/` later)"; `app/Controllers/Home.php:9` returns `view('welcome_message')`; `app/Views/welcome_message.php` is the stock "Welcome to CodeIgniter 4!" page. Repo-wide grep finds NO other reference to `Home`/`welcome_message` (routes, controllers, tests) — deletion is reference-safe. The maintenance filter wiring (`app/Config/Filters.php:119+`) already covers the `''` pattern (the home page) — a new root route stays gated.
2. **FM-ST-02 (P1) confirmed.** `app/Views/storefront/catalog/detail.php:163-199` renders the licenses section as a READ-ONLY table (License | Price) — no form, no POST target, no wishlist action (wishlist UX is Batch C). The backend surface is complete and safe: `POST /cart/items` (route `cart-add-item`, session filter) → `CartController::addItem()` (`modules/Cart/Presentation/CartController.php:65-96`) validates `product_slug`/`license_option_id`/`quantity` request rules and delegates to `Modules\Cart\Application\Commands\AddItemToCart::handle()` — which re-validates server-side: published product (`findPublishedBySlug`), active option scoped to the product (`findActiveOption($productId, $licenseOptionId)` — a foreign option id is refused without an existence oracle), unpriced refusal, quantity bounds (1..99, `CartRules`), and single-currency cart enforcement. No price is ever read from the client. Only the VIEW lacks the buyer action.

Construction facts (verified in-source): the route-level `'namespace'` option is a real CI 4.7.7 mechanism (`vendor/.../Router/RouteCollection.php:1399-1405` — `options['namespace']` is prepended when the handler string carries no namespace), so the Catalog module's own routes file can register `/` without a stand-in app controller; the detail payload's option rows carry `id`/`price_override`/`is_default`/`is_active`/`template_name` (`PublicCatalogQuery::composeDetail()` → `ProductLicenseOption::toArray() + template_name`) and the product row carries `slug`/`currency`/`price_amount_minor` (`ProductRepository::PROJECTION`) — every field the form needs is already in the ViewModel; the catalog index view's filter/pagination links are hardcoded to `/catalog/products`, so rendering that view at `/` keeps every canonical target; `FeatureTestTrait::setupRequest()` (`vendor/.../Test/FeatureTestTrait.php:340-357`) sets the SiteURI path verbatim and `Router::checkRoutes()` matches the `'/'` route key explicitly — `get('/')` exercises the root route in the feature lane.

## 3. Design

1. **`modules/Catalog/Config/Routes.php`** — in the public storefront section, before the `catalog` group: `$routes->get('/', 'PublicCatalogController::index', ['as' => 'storefront-home', 'namespace' => 'Modules\Catalog\Presentation']);` The Catalog module now owns `/` (the central aggregator's "Catalog module replaces `/` later" note retires). No app-side stand-in controller; no filter (guests read; maintenance stays wired by URI pattern).
2. **`app/Config/Routes.php`** — remove the temporary home route + comment block. **Delete** `app/Controllers/Home.php` and `app/Views/welcome_message.php` (no references remain — INV FM-ST-01).
3. **`app/Views/layouts/public.php`** — nav gains `Collections` (`/catalog/collections`) and `Search` (`/search`) links so the acceptance link set (catalog, search, collections, account, cart) is present on every public page.
4. **`app/Views/storefront/catalog/detail.php`** — the licenses section becomes the add-to-cart form: `<form method="post" action="/cart/items">` + `csrf_input()` + hidden `product_slug`; the options table gains a radio column (`name="license_option_id"`, `value` = option `id`, `checked` on `is_default`, `disabled` + an "Unavailable" marker on unpriced rows); a `quantity` number input (`min=1`, `max=\Modules\Cart\Config\CartRules::QUANTITY_MAX`, `value=1`, `required`); a submit button. The price column stays display-only. The "Purchases snapshot the price and license at checkout time." note stays.
5. **Guest UX:** the form renders for everyone; the session filter turns a guest submission into the login redirect (the "clear next action" of the acceptance). No client-side price math is introduced anywhere.
6. **No migration or schema path is touched** (PK/FK audit N/A — verified in §6).

## 4. TDD plan (red → green, executed by CI — PHP unavailable in the sandbox)

**New `tests/feature/Modules/Catalog/StorefrontHomeTest.php`** (FM-ST-01):
- Root-renders-storefront lane: stage a published product → `GET /` → 200; sees the listing heading ("Browse font families") and the staged card; `assertDontSee('Welcome to CodeIgniter')` (the welcome content is gone).
- Published-only lane: stage a published + a draft family → root shows the published card only.
- Guest-state lane: `GET /` sees "Sign in" and NOT "Sign out" (guest state correct).
- Link-set lane: `GET /` carries `href="/catalog/products"`, `href="/catalog/collections"`, `href="/search"`, `href="/account/library"`, `href="/cart"`; every target resolves — `catalog/products` 200, `catalog/collections` 200, `search` 200, `account/library` redirect, `cart` redirect (never 404).
- Root/canonical equivalence lane: `GET /catalog/products` still 200 (the canonical listing is untouched).

**New `tests/feature/Modules/Catalog/ProductDetailPurchaseTest.php`** (FM-ST-02; staging mirrors `CartAccessTest` — catalog + cart tables explicit, Shield login helpers, `withCsrf`):
- Form-presence lane: `GET /catalog/products/<slug>` (staged published product with a priced option) sees the form (`method="post"` + `action="/cart/items"`), the CSRF hidden field, the hidden `product_slug`, the radio `name="license_option_id"` with the option id (checked on the default), the `quantity` input, and the submit control; the price stays display text (assertSee "49.00 USD").
- Unpriced lane: product with NULL price + NULL `price_override` → the option radio renders `disabled` (not submittable).
- Guest-submission lane: POST the form payload + CSRF without a session → login redirect, NO cart row.
- Buyer happy path: login → POST the form payload (quantity 2) → redirect; exactly ONE cart row for the buyer (quantity persisted); `GET /cart` sees the item with the server-resolved unit price + subtotal (49.00 / 98.00 pattern).
- Foreign-option lane: POST `product_slug` of product A with `license_option_id` belonging to product B → refusal redirect (flash error), NO row created (server-side scoping evidence — an option id from another product never lands).
- Quantity-bound lanes: quantity 0 and quantity 100 refused by the request rules; no rows.
- **Checkout-initiation integration lane** (the re-audit's form → cart row → checkout initiation): stage checkout tables too; login → POST `/cart/items` (form payload) → POST `/checkout/sessions` + CSRF → redirect to `/checkout/{ref}`; `GET /checkout/{ref}` → 200 (the buyer journey continues past the cart).

**Frozen:** all non-Catalog/non-root lanes; `CartAccessTest`, `CheckoutAccessTest`, `PublicCatalogVisibilityTest`, `CollectionsPageTest` untouched; MysqlConcurrency zero-skips posture unchanged (no new concurrency lane — this batch has no concurrency semantics).

## 5. Gates

- CI on the batch commit: Tests / Security suites, MysqlConcurrency (env-gated, ZERO skips), migration-gate chain (inventory/pre/migrate --all/post/migrate:status — UNCHANGED manifest, must stay PASSED), composer audit (RECORD-ONLY), frontend build — all green.
- Acceptance (re-audit §3 FM-ST-01/02): root renders the actual storefront with a resolving link set and no welcome content; product detail exposes a CSRF-protected add-to-cart form submitting identifiers + quantity only, with unpriced options unsubmittable and the server-side validation chain unchanged.
- The new lanes are source-level HTTP evidence. NOT claimed: browser/VLM visual proof against reference images, load runs, real SMTP — owner-side gates unchanged (FM-ST-12 etc.).

## 6. Boundaries (explicitly out of this batch)

- Batch C (FM-ST-07 wishlist UX + FM-ST-09 specimen attribute), Batch D remainder (FM-ST-12 production sender/SMTP + boot guard), Batch E (FM-ST-13 matrix reconciliation, FM-ST-14 k6 staging) — separate batches in the re-audit's order.
- FM-ST-05 (MFA), FM-ST-06 (session revocation), FM-ST-08 (newsletter scope) — OWNER DECISIONS; no mechanism invented here.
- No migration/schema change (this batch touches no `*/Database/Migrations/**`) — migration PK/FK property audit N/A; the `migrations:gate` manifest must stay PASSED and unchanged.
- frontend-design/VLM/reference-image comparison: N/A — view-seam batch without a browser capture path in this sandbox (the re-audit's own §7 limitation stands). Scale/measurement: N/A — no performance-path change; the root now renders the same query budget the catalog listing already serves.
