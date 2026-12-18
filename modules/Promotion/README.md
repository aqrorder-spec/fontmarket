# Promotion module — post-MVP inert placeholder

> Status: **INERT** (wave-6 stub, PLAN step 19 / SPEC §3). No code, no
> routes, no migrations, no tables, no events, nothing scheduled in
> `Config\Tasks`. This README is the module's only MVP artifact. The
> owner activates the module in a future engagement by creating the
> standard module tree (`Domain / Application / Infrastructure /
> Presentation / Database / Tests`) per `docs/CONVENTIONS.md`.

## Scope (PRD v2.1 §6.10 — Promotion & Marketing, "MKT"; summarized)

- Coupons: percentage or fixed amount.
- Usage limits: per user / global / per product / per creator.
- Start/end dates with timezone.
- Minimum cart amount and eligible license(s).
- Campaign landing pages; abandoned-cart notification; new-product
  announcements; referral/affiliate tracking.

## Invariants the future module must carry (from §6.10)

- Every promotion validates server-side with unambiguous rule
  combinations.
- Applied promotions are stored in the order snapshot at checkout time.
- No promotion may change a price after payment is initiated.

## Integration posture when activated

- Pricing truth stays owned by Catalog (`ProductPricingQueryInterface`
  seam); Promotion only adjusts checkout-time snapshot inputs.
- Nothing here is scheduled in `Config\Tasks` in the MVP.
