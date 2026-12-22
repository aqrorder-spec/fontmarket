# ADR-0024 — Supported currencies IDR + USD; explicit precision and rounding rules

- **Status**: ACCEPTED (2026-12-22, session 15; owner decision
  "Supported currencies: IDR, USD" confirmed as a project requirement)
- **Context**: DEC-008 (default currency) remains TBD; the codebase had
  NO single currency allowlist (Settings catalog carried USD/IDR/EUR,
  Finance payout list ['USD'], Notification templates hardcoded 'USD',
  no gate at cart/checkout/order/payment). The owner now fixes the
  SUPPORTED set. A real precision defect was also found in
  `Money::fromDecimal` (see Decision 3).

## Decision

1. **Single closed marketplace set**: `Common\Money\SupportedCurrencies::ALL
   = ['IDR', 'USD']` — enforced SERVER-SIDE at every persistence gate:
   catalog pricing write (`CreatorProductPricingController` in_list +
   assert), checkout session opening (`InitiateCheckout` →
   `UnsupportedCheckoutCurrency` for drifted carts), order placement
   (`PlaceOrder` money floor), payment initiation (`InitiatePayment` →
   `UnsupportedCurrency`), persisted-settings allowlist
   (`SettingsCatalog::CURRENCIES`, EUR removed). Frontend validation
   stays UX-only. `Money` (the kernel VO) still accepts any valid
   ISO-4217 shape — the ALLOWLIST is a business rule applied at the
   write gates, which keeps the kernel generic (Finance ledger
   mechanics tests with other codes remain legitimate).
2. **Precision and rounding** (explicit, per the owner requirement):
   minor units = major × 100 for BOTH currencies (IDR sen-consistent
   storage; Money invariant); decimal input is accepted with 0–2
   fraction digits only; computed money (commission `percentBps`) keeps
   integer division semantics (floor, no invented rounding-up policy);
   display renders 2 decimals. **Rounding policy for DISPLAY of IDR**
   (sen unused in practice) is a presentation choice, not a persistence
   rule — persistence is unchanged and exact in minor units.
3. **Precision defect fixed**: `Money::fromDecimal` accepted 1–4
   fraction digits while scaling by 100 — `"125.123"` silently became
   minor `12623` (corruption). The input lane feeds user-supplied
   catalog pricing and Finance payout amounts, so it was exploitable.
   Now >2 fraction digits is REJECTED (never truncated, never
   corrupted); regression lanes cover 3 and 4 digit rejections and
   1–2 digit round-trips.
4. **Display ≠ settlement** (owner rule, restated as an invariant):
   a displayed conversion is never a settlement; no exchange-rate
   source, conversion policy, settlement policy, or cross-currency
   financial rule is invented anywhere. The order's ORIGINAL currency
   and amount are preserved end-to-end (checkout → order snapshot →
   payment attempt → webhook cross-check), which the existing
   `AmountMismatch`/`CheckoutCurrencyMismatch`/webhook amount-gate
   lanes prove.
5. **Provider capability ≠ marketplace set**: each payment adapter
   declares its own provider capability list and refuses the rest
   (ADR-0021: PayPal's official REST list excludes IDR — the
   IDR payment route is TBD DEC-IDR-PAYMENT-ROUTE, owner-decided).
   Webhook-reported currencies are cross-checked against the persisted
   order (existing PAY-003/PAY-005 lanes) — a webhook in an
   unsupported currency can never match an order.

## Consequences

- DEC-008 (the DEFAULT currency when a product/owner has none) stays
  TBD — the supported set and the default are different decisions.
- Any future currency addition is an owner decision that changes
  `SupportedCurrencies::ALL` + the settings catalog + a provider
  capability review — one closed list, one place to change.
