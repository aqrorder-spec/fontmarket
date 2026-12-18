# Engagement module — post-MVP inert placeholder

> Status: **INERT** (wave-6 stub, PLAN step 19 / SPEC §3). No code, no
> routes, no migrations, no tables, no events. This README is the module's
> only MVP artifact. The owner activates the module in a future engagement
> by creating the standard module tree (`Domain / Application /
> Infrastructure / Presentation / Database / Tests`) per
> `docs/CONVENTIONS.md`.

## Scope (PRD v2.1 §6.11 — Reviews & Wishlist, "ENG"; summarized)

- Buyer reviews gated by a verified purchase/eligibility policy.
- Reviews are moderatable and reportable.
- Wishlists are owner-only by default; may be opened as a public
  collection.
- Rating aggregates may be stored as materialized values/cache, but source
  reviews remain preserved.
- Suspended/deleted reviews must never render, and reviews must never be
  turned into fake endorsements.

## Integration posture when activated

- Purchase/eligibility checks resolve through the License entitlement seam
  (owner-verified entitlements), not client claims.
- Moderation surfaces reuse the Admin module's moderation patterns
  (queue + audit).
- Nothing here is scheduled in `Config\Tasks` in the MVP.
