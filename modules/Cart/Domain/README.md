# Cart module — domain notes

## Tables owned (CHK-001..006; PRD §6.5)

Two tables, created by `modules/Cart/Database/Migrations/
2026-12-18-050000_CreateCartTables.php` (fixed PLAN.md §3 order — after
products/product_license_options so the FK targets exist):

- `carts` — one row per user (UNIQUE `user_id`), plus the currency resolved
  from the first item (`currency` CHAR(3) NULL until resolution).
- `cart_items` — one row per (cart, product, license option) triple, with a
  quantity (1..99 at the use-case level).

## No price columns, anywhere (CHK-002 — recorded decision)

The cart schema deliberately stores **identifiers and quantities only**.
Unit prices and totals are resolved **live** on every read through the
Catalog pricing seam (`ProductPricingQueryInterface`) — a stored price would
be a stale-price hazard; the browser price is never stored, never trusted,
and never accepted as input (FRONTEND-DATA-01/02).

## Purchasability revalidation (CHK-001 spirit)

`AddItemToCart` validates the product is published and the option active at
mutation time; `CartReadQuery` revalidates on every read and surfaces stale
rows (product unpublished, option deactivated, price no longer resolvable,
currency drift) as `inactive: true` view rows — the buyer SEES them, they are
never silently priced.

## Cross-module seams consumed (PRD §8.3 — reads via explicit contracts)

- `Modules\Catalog\Application\Contracts\PublishedProductQueryInterface` —
  add-time published-product lookup by slug (resolved via
  `Modules\Catalog\Config\Services::publicCatalogQuery()`).
- `Modules\Catalog\Application\Contracts\ProductPricingQueryInterface` —
  live option/pricing reads (resolved via
  `Modules\Catalog\Config\Services::productPricingQuery()`).
- `Modules\License\Application\Contracts\LicenseOptionQueryInterface` —
  license template display names for the cart view (resolved via
  `Modules\License\Config\Services::licenseOptionQuery()`), mirroring how
  the Catalog module itself resolves template names.

**Documented seam gap:** no frozen Catalog seam resolves a product's
identity fields (slug/display name/status/base price) FROM an id, which the
cart read path needs (cart_items stores the stable id, not the mutable slug).
Following the Search-module MVP precedent (its PublishedProductProjection is
a sanctioned read-only projection over Catalog tables), the gap is isolated
behind `Domain\Contracts\CartProductProjectionInterface` with ALL Catalog
table/column assumptions centralized in ONE implementation
(`Infrastructure/Repositories/CartProductProjection.php`) — the single
reconciliation point. When Catalog exposes an id-based public product query,
only that implementation changes.

## Domain events

None (PRD §6.5 lists no cart events; no outbox usage was invented — cart
mutation analytics events land with the future Analytics module).

## TBD (DEC-008 discipline — no invented business rules)

- `CART_TTL_SECONDS` (30 days) — cleanup TTL, marked TBD in
  `Modules\Cart\Config\CartRules`.
- Mixed-currency policy — the current single-currency guard is the MVP
  behavior; the policy itself is TBD.

## State machine

None — a cart has no status; TTL cleanup (CHK-006) is a batch delete of
stale rows, not a transition. `Common\State\TransitionGuard` is therefore
not used by this module.
