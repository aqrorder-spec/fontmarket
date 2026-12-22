# Engagement module — reviews & wishlist (ENG, activated)

> Status: **ACTIVE** — activated by the owner's post-MVP scope decision
> (2026-12-23) per **ADR-0026** (`docs/ADR/ADR-0026-engagement-reviews-wishlist-activation.md`).
> The module owns real code, routes, migrations, tables and tests.
>
> Authoritative requirement: `docs/PRD-v2.2.md` §6.11 (ENG).
> Implementation reference: `docs/audit/MODULE-COMPLETION-MATRIX.md` §2.18.

## Implemented

| Capability | Entry point |
|---|---|
| Review submission (verified-purchase gate) | `Application/Commands/SubmitReview.php` — eligibility via the License `EntitlementQueryInterface::findActiveForProduct` seam (ADR-0026 §2) |
| Own-review edit (pending window) | `Application/Commands/UpdateOwnReview.php` |
| Own-review soft delete (evidence preserved) | `Application/Commands/DeleteOwnReview.php` |
| Review reporting (one per review/reporter) | `Application/Commands/ReportReview.php` |
| Review moderation (approve/reject/suspend/reinstate) | `Application/Commands/ModerateReview.php` — `engagement.reviews.moderate` |
| Report resolution (dismiss/confirm — no auto-suspension) | `Application/Commands/ModerateReviewReport.php` |
| Wishlist create/list (default PRIVATE) | `Application/Commands/CreateWishlist.php`, `Application/Queries/WishlistQuery.php` |
| Wishlist items (published-product floor, unique pairs) | `Application/Commands/AddWishlistItem.php`, `Application/Commands/RemoveWishlistItem.php` |
| Wishlist visibility switch (public collection) | `Application/Commands/UpdateWishlistVisibility.php`, `Domain/Policies/WishlistVisibilityPolicy.php` |
| Public review listing + rating summary (computed, never materialized) | `Application/Queries/ReviewQuery.php` |
| Moderation queue/detail reads | `Application/Queries/AdminReviewQuery.php` |
| Controllers | `Presentation/ReviewController.php`, `Presentation/WishlistController.php`, `Presentation/AdminReviewModerationController.php` |
| Routes | `Config/Routes.php` |
| Service registration | `Config/Services.php` (module list in `app/Config/Modules.php`) |
| Tables | `Database/Migrations/` — `reviews`, `wishlists` + `wishlist_items`, `review_reports` |
| Rules constants | `Config/EngagementRules.php` |

Route surface (repository conventions: POST + action subpaths, account
area `/account/*`, slug-addressed storefront — the owner instruction's
route list honored in substance, see ADR-0026 §9):

- `GET|POST /catalog/products/{slug}/reviews` — public list / submit
- `POST /reviews/{id}/update|delete|report` — own-review + report lane
- `GET|POST /account/wishlists` — owner manager / create
- `POST /wishlists/{id}/items`, `POST /wishlists/{id}/items/{productId}/remove`, `POST /wishlists/{id}/visibility`
- `GET /wishlists/{id}` — public collection view (private = 404)
- `GET /admin/reviews`, `GET /admin/reviews/{id}`, `POST /admin/reviews/{id}/moderate|reports`

## Approved policy readings (ADR-0026 — nothing invented in code)

- **Eligibility**: an ACTIVE License entitlement for the product
  (pending/failed payments never qualify; carts and client-claimed
  order ids are never consulted).
- **Rating scale**: whole stars 1..5.
- **Duplicate policy**: one review per (buyer, product) —
  `UNIQUE(buyer_id, product_id)` + concurrency regression test.
- **Moderation model**: pre-moderation (submit → pending →
  approved/rejected; approved → suspended → approved). Owner edits only
  while pending; deletion is soft and preserves moderation evidence.
- **Reports**: one per (review, reporter); a report never auto-suspends
  a review — resolution and the review decision are separate explicit
  moderator actions.
- **Wishlists**: PRIVATE by default; public collections are anonymous-
  readable; mutations owner-only. Items are pure references — product
  cards resolve live through the Catalog seam (no price/name copies).
- **Rating aggregate**: computed COUNT/GROUP BY on read (never
  materialized — no cache-invalidation surface).

## Integration posture

- Verified-purchase reads run through the frozen License
  `EntitlementQueryInterface` seam (additive `findActiveForProduct()`,
  bridged by `Infrastructure/LicenseReviewEligibilityQuery` — the
  Delivery `LicenseEntitlementProvider` pattern).
- Wishlist product floors/cards run through the frozen Catalog
  `PublishedProductQueryInterface` seam (additive
  `findPublishedCardById()` / `findPublishedCardsByIds()`).
- Authorization: `engagement.reviews.moderate` (moderator + admin) for
  moderation; buyer commands are object-ownership-scoped (IDOR floor).
  Audit events: `engagement.review_submitted|updated|deleted|moderated`,
  `engagement.review_reported|report_resolved`,
  `engagement.wishlist_created|item_added|item_removed|visibility_changed`.
- Source-of-truth posture: review rows are moderation evidence — the
  module carries NO cache tokens (enforced by
  `NoCacheInSourceOfTruthModulesTest`).

## Deferred — post-MVP backlog (not implemented)

- Review replies / Q&A threads.
- Incentivized or verified-badge review programs.
- Social feeds / follow surfaces.
- Wishlist sharing beyond the public-collection switch (collaborative
  lists, gift registries).

Activating any of these requires a fresh owner scope decision and an
ADR; their absence is the approved scope boundary, not a gap.
