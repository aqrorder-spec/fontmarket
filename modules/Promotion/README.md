# Promotion module — MKT coupon core (implemented) + post-MVP backlog

> Status: **ACTIVE (coupon core)** — activated by the approved Phase-6
> batch 2026-12-21 per ADR-0019 (scope decision: the coupon core was
> approved; campaign/abandoned-cart/referral surfaces remain post-MVP).
> The module owns real code, routes, migrations, tables and tests. The
> sections below state exactly what is implemented versus deferred, so
> the README can never again claim inertness against shipped code.
>
> Authoritative requirement: `docs/PRD-v2.2.md` §6.10 (MKT).
> Implementation reference: `docs/audit/MODULE-COMPLETION-MATRIX.md`
> §2.16 (Promotion).

## Implemented — coupon core (ADR-0019 scope)

| Capability | Entry point |
|---|---|
| Coupon creation (server-side validated rules) | `Application/Commands/CreateCoupon.php` |
| Coupon rule updates | `Application/Commands/UpdateCoupon.php` |
| Coupon activation / deactivation | `Application/Commands/SetCouponActive.php` |
| Coupon evaluation at checkout (pure read) | `Application/Commands/EvaluateCoupon.php` — `evaluate()` |
| Coupon redemption recording (order snapshot) | `Application/Commands/RecordCouponRedemption.php` — `record()` |
| Checkout integration (frozen seams) | `Application/Contracts/CartPromotionInterface.php`, `Application/Contracts/CouponRedemptionRecorderInterface.php` (consumed by `modules/Checkout`) |
| Coupon redemption ledger (usage evidence) | `Domain/Entities/CouponRedemption.php` + `Infrastructure/Repositories/DatabaseCouponRedemptionRepository.php` |
| Admin coupon surface (CRUD + lifecycle + ledger view) | `Presentation/AdminCouponsController.php` — `index()`, `store()`, `update()`, `activate()`, `deactivate()`, `redemptions()` |
| Routes | `Config/Routes.php` (`/admin/promotions/coupons*`; buyer-side coupon lane lives in Checkout) |
| Service registration | `Config/Services.php` |
| Tables | `Database/Migrations/2026-12-21-164000_CreatePromotionTables.php` (`coupons`, `coupon_redemptions`) |
| Rules constants | `Config/PromotionRules.php` |

Checkout integration notes (frozen — do not change without an ADR and
approval): `CartPromotionInterface::evaluate` runs the fixed rule order
identity → window → global limit → per-user limit → minimum cart →
eligible licenses, and an inactive coupon is deliberately
indistinguishable from an unknown one (no enumeration leak);
`CouponRedemptionRecorderInterface::record` consumes the redemption
slot at order placement with `UNIQUE(order_id)` idempotency, storing
the full rule snapshot at redemption time (PRD §6.10: every promo is
stored in the order snapshot; no promotion may change a price after
payment is initiated — platform-funded discount per ADR-0019).

## Deferred — post-MVP backlog (not implemented)

The following §6.10 surfaces are **not** built (no code, routes,
migrations, tables, events; nothing scheduled in `Config\Tasks`):

- Campaign landing pages (campaign entities + scheduling).
- Abandoned-cart notifications (marketing-communication consent lane).
- New-product announcements.
- Referral tracking.
- Affiliate tracking.
- Advanced campaign reporting.

Activating any of these requires a fresh owner scope decision and an
ADR (the ADR-0019 pattern); do not treat their absence as a defect —
it is the approved scope boundary, not a gap.

## Invariants carried by the implementation

- Every promotion validates server-side with unambiguous rule
  combinations (entity floor + `EvaluateCoupon` rule order).
- Applied promotions are stored in the order snapshot at checkout time
  (`coupon_redemptions.coupon_snapshot` + `orders.coupon_snapshot`).
- No promotion changes a price after payment is initiated
  (redemption happens at order placement only).

## Integration posture

- Pricing truth stays owned by Catalog (`ProductPricingQueryInterface`
  seam); Promotion only adjusts checkout-time snapshot inputs.
- Source-of-truth posture (ADR-0019): the module owns the
  `coupons`/`coupon_redemptions` tables and deliberately carries NO
  cache tokens (enforced by `NoCacheInSourceOfTruthModulesTest`).
- Admin authorization: `promotions.coupons.manage` (admin only per
  `docs/permission-matrix.md`), re-verified inside every command.
