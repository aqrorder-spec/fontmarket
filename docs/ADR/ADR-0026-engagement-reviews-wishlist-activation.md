# ADR-0026 — Engagement module activation: reviews & wishlist (ENG, post-MVP)

- **Status**: ACCEPTED (2026-12-23; the PRD §4.2/§6.11 post-MVP gate
  "activation requires a fresh PO scope change" is exercised by the
  owner's stub-remediation instruction — "create the following
  structure", full DDD tree, entity/command/route specifications)
- **Context**: PRD v2.2 §6.11 (ENG) defines Reviews & Wishlist as a
  post-MVP module. `modules/Engagement/` shipped as an INERT placeholder
  (README only). The owner's 2026-12-23 instruction activates the module
  with explicit structure, entity methods, command semantics, database
  design and route surface. PRD text leaves several policy details open
  ("purchase/eligibility policy yang disahkan"); this ADR records the
  approved readings so no code invents policy silently.

## Decision

1. **Scope**: buyer reviews with verified-purchase eligibility, own-review
   edit/delete, review reporting, admin moderation (queue + decisions),
   per-product public review listing with rating summary, and owner
   wishlists with a private-default/public-collection switch. Nothing
   else (no review replies, no incentivized reviews, no social feeds).
2. **Review eligibility** = the buyer holds an ACTIVE License entitlement
   covering the product (`EntitlementStatus::ACTIVE`). Pending/failed
   payments never create entitlements, so they never qualify; cart
   contents and client-claimed order ids are never consulted. The check
   runs through the License module's frozen `EntitlementQueryInterface`
   seam, extended ADDITIVELY with `findActiveForProduct()` (the seam's
   own frozen-note sanctions additive methods; signatures unchanged).
3. **Rating scale**: integer 1..5 stars (PRD is silent; the owner
   instruction's `rating_1_count..rating_5_count` summary fixes the
   scale). Constant lives in `EngagementRules`, enforced in the entity.
4. **Duplicate-review policy**: one review per (buyer, product) —
   enforced by `UNIQUE(buyer_id, product_id)` on `reviews` plus a
   concurrency regression test; the pre-insert lookup is advisory only
   (races surface as `DuplicateReview` domain conflicts).
5. **Moderation model — pre-moderation**: a submitted review starts
   `pending` (not publicly visible); a moderator approves (visible) or
   rejects (hidden, reason recorded). Approved reviews may later be
   suspended (hidden, reason) and re-instated. State machine via
   `TransitionGuard`: pending→[approved, rejected],
   approved→[suspended], suspended→[approved]. Owner edits are allowed
   only while `pending` (an approved review is a published record);
   owner delete is a soft delete (`deleted_at`), never a row erasure.
   Moderation evidence (status, reason, actor, timestamps) is preserved
   on the review row and in audit events.
6. **Reports**: authenticated users report a review with a reason and
   optional details; one report per (review, reporter) —
   `UNIQUE(review_id, reporter_id)`. A report NEVER auto-suspends a
   review; moderators resolve reports (dismiss / confirm) and decide
   review status separately. `review_reports` status machine:
   open→[dismissed, confirmed].
7. **Wishlists**: default visibility PRIVATE; a wishlist may be switched
   PUBLIC and then read by anyone (anonymous included); mutations are
   owner-only regardless of visibility. `UNIQUE(wishlist_id, product_id)`
   per item; wishlist rows store NO product truth (no price/name copy) —
   product cards resolve live through the Catalog
   `PublishedProductQueryInterface` seam, extended ADDITIVELY with
   `findPublishedCardById()` (lightweight card, no composed detail
   budget, no cache token).
8. **Rating aggregates**: NOT materialized. `ratingSummary()` computes
   COUNT/GROUP BY over the reviews rows on each read (indexed by
   `(product_id, status)`); moderation/soft-delete changes are therefore
   always immediately consistent — no cache invalidation surface exists
   (PRD §6.11 allows materialization but does not require it).
9. **Routes follow repository conventions** (lowercase dashed, POST +
   action subpaths — the codebase carries no PATCH/DELETE routes; the
   instruction's route list is honored in substance): public
   `/catalog/products/{slug}/reviews`, authenticated
   `/account/wishlists*` (account-area prefix per PRD §11.2), public
   collection view `/wishlists/{id}`, moderation `/admin/reviews*`.
10. **Authorization**: new permission `engagement.reviews.moderate`
    (moderator + admin), enforced inside every moderation command; the
    buyer commands are object-ownership-scoped (IDOR floor). Engagement
    joins the source-of-truth cache guard (review rows are moderation
    evidence — no cache tokens in the module).
11. **Database**: `reviews`, `wishlists`, `wishlist_items`,
    `review_reports` (three reversible six-digit migrations; FKs to
    `users.id` INT(11) and `products.id` BIGINT unsigned per the
    pair-type rule; no cascading deletes on moderation evidence —
    RESTRICT everywhere, soft delete for hiding).

## Consequences

- The frozen License and Catalog seams gain one method each
  (backward-compatible additions; their fakes/stubs are extended in the
  same commit so test doubles keep the full interface method set).
- `MigrationInventoryTest` module count moves 26 → 29; the architecture
  guards gain the Engagement module.
- Future post-MVP MKT items (campaigns, abandoned-cart mail) are NOT in
  scope here; they keep their ADR-0019 deferred posture.
- If the owner later wants post-moderation (auto-publish), only the
  initial status constant and the state map change — the entities,
  seams and tables stay.
