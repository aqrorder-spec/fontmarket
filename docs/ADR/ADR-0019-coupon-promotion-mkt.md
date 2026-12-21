# ADR-0019 — Coupon/Promotion scope and funding posture (MKT, Phase-6)

- **Status**: ACCEPTED (2026-12-21; the PRD approval gate "Coupon/promotion
  bila disetujui" is exercised by the owner's instruction to execute the
  Phase-6 coupon item)
- **Context**: PRD §6.10 defines the post-MVP MKT module ("dapat mencakup"
  — an open-ended list). The Phase-6 deliverable gated on approval is the
  coupon CORE; the broader marketing surface stays post-MVP.

## Decision

1. **Scope — the coupon core only**: code redemption at checkout with
   server-side validation (window, global/per-user usage limits, minimum
   cart, eligible license templates), integer minor-unit discount math,
   the order snapshot storage, the insert-only redemption ledger, and the
   admin surface. Campaign landing pages, abandoned-cart notifications,
   new-product announcements and referral/affiliate tracking remain
   post-MVP (unchanged PRD §6.10 posture).
2. **Funding — the platform absorbs the discount** (platform-funded):
   the discount lives ONLY at the order level (`orders.discount_minor` +
   `orders.coupon_snapshot`); per-item creator payables are untouched, so
   the FIN-001 commission snapshot and the append-only ledger compute
   from the FULL line prices. Rationale: PRD is silent on the split, every
   placed order is immutable money history, and per-item pro-rata
   allocation would touch the Finance module's commission basis for a
   policy the PRD never fixed.
3. **Usage counting — a redemption slot is consumed when an ORDER is
   placed carrying the coupon** (the `coupon_redemptions` row, UNIQUE per
   order). An unpaid-but-placed order conservatively holds its slot;
   abandoned/failed checkouts never redeem.
4. **Pricing discipline**: the coupon is re-evaluated LIVE at confirm
   (CHK-002) — a refusal is LOUD (`CouponNoLongerValid`), never a silent
   price change; and no price can change after payment initiation because
   the order row is placed before payment and immutable afterwards (PRD
   §6.10 invariant, inherited from CHK-003).
5. **Cache posture**: Promotion is a source-of-truth module and carries
   zero cache tokens (correctness at checkout outranks read frequency) —
   enforced by `NoCacheInSourceOfTruthModulesTest` (Promotion added).

## Consequences

- The buyer sees the exact refusal reason at apply and confirm time
  (machine-readable, no coupon enumeration via inactive codes).
- A later S3-style owner decision (e.g. shared funding) changes only the
  discount computation + an order-snapshot field; the seams
  (`CartPromotionInterface`, `CouponRedemptionRecorderInterface`) stay.
- `orders.coupon_snapshot` joins `commission_config_snapshot` as the
  second JSON snapshot column on the money-frozen order row.
