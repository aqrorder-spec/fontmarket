# ADR-0025 — Pre-order payment-route capability preflight (provider x currency)

- **Status**: ACCEPTED (2026-12-22, session 17; fixes the Session-16 audit
  finding "PayPal refuses IDR only at the provider call, leaving an
  orphaned pending_payment order and a generic buyer failure")
- **Context**: DEC-006 closed on PayPal (ADR-0021) and the marketplace
  currency set closed on IDR/USD (ADR-0024) in session 15. PayPal's
  official REST-API currency list does NOT include IDR, so a PayPal x IDR
  route is doomed by construction. Until session 17 that doom was only
  discovered AFTER order placement (the adapter's createPayment check),
  producing an orphaned `pending_payment` order, no payment-attempt row,
  and a generic confirmation failure for the buyer. DEC-IDR-PAYMENT-ROUTE
  (which provider carries IDR) remains an OPEN owner decision — this ADR
  is about moving the REFUSAL earlier, never about choosing the route.

## Decision

1. **A new additive cross-module seam** `ProviderCapabilityQueryInterface`
   (Payment module, `Modules\Payment\Application\Contracts`) with one
   method `assertRouteSupported(string $currency): void`. The frozen
   contracts (PaymentGatewayInterface, InitiatePaymentInterface,
   PaymentStatusQueryInterface) are UNCHANGED — this is a pure addition,
   the same guarded-bridge discipline as the other two Payment seams
   (`PaymentProvider::providerCapabilityQuery()`).
2. **Provider capability rules stay INSIDE the Payment module**:
   `ProviderCapabilityQuery` maps the configured provider id (env
   `payment.provider`, DEC-006) to its declared capability set — `fake`
   accepts the marketplace set (dev/test posture), `paypal` carries
   PayPal's own public REST list (read from the adapter's
   `REST_CURRENCIES` class constant WITHOUT instantiating the live
   adapter: a capability inquiry requires no credentials, no transport,
   no OAuth token — a pure lookup). An id with no registered capability
   declaration fails LOUD (GatewayUnavailable — mirrors the adapter
   registry). A provider registered in the adapter registry but missing
   a capability row is likewise refused: registering an adapter means
   declaring its capability set in the same change.
3. **The Checkout confirm use case calls the seam between its state
   gate and order placement** (after live revalidation/pricing, right
   before `placeOrder`): an unsupported provider x currency route is
   refused as `PaymentRouteRefused` with NO order row, NO payment
   attempt, NO doomed provider call. Checkout never hardcodes provider
   capability rules — it consumes the seam verdict only.
4. **Marketplace floor is re-asserted first** inside the query (the
   same gate `InitiatePayment` re-asserts against the persisted order
   at step 2b): a currency outside the marketplace set is refused
   identically on both paths; the preflight never refuses a WIDER set.
5. **Never a conversion**: the refusal is the fail-closed half of
   DEC-IDR-PAYMENT-ROUTE. No IDR->USD exchange, no alternative-provider
   fallback, no silent retry through a different route. When the owner
   ratifies the IDR route (a local provider, a PayPal-currency
   workaround, or restricting IDR pricing), the change is a capability
   declaration + this seam's verdict — nothing else moves.
6. **Post-placement handoff failure translated for the buyer**
   (session-17 P1, same change set): a gateway failure while opening the
   payment session (outage/timeout/invalid response — the Payment
   module surfaces all of them as `GatewayUnavailable`) becomes the
   buyer-safe `PaymentHandoffFailed`: order exists in `pending_payment`,
   no attempt row, session stays `initiated`, so a retry replays the
   SAME order (placement idempotency key) — never a second order. The
   provider's failure detail rides in `->reason()` for the log lane
   only. A third surface completes the set (caught by the session-17
   regression lane): an unregistered provider id also refuses at the
   payment seam RESOLUTION while the confirm service itself is built —
   the controller translates that `GatewayUnavailable` to the same
   buyer-safe provider-unavailable vocabulary; no order row exists in
   that path either.
7. **Idempotency preserved**: the preflight is deterministic and
   side-effect-free, so a replayed confirm behaves identically; the
   state-machine gate (initiated->confirmed) still fires first for
   already-confirmed sessions; the Order module's UNIQUE idempotency key
   remains the second belt beneath it.

## Consequences

- The buyer receives domain-specific, buyer-safe reasons (names the
  currency, states no order was placed / nothing was charged, directs
  to support) instead of a generic failure; provider ids, capability
  lists, credentials and transport internals stay in the log lane.
- Regression lanes (unit + full-stack HTTP feature over the real DI)
  cover: PayPal x USD accepted; PayPal x IDR refused pre-order (no
  orders/attempts rows); fake x IDR accepted dev/test; unknown
  provider refused; double-confirm idempotent; handoff failure keeps
  exactly one order and stays retryable.
- Existing valid routes are unchanged (USD on PayPal; both currencies
  on the fake dev/test adapter); webhook verification and settlement
  rules are untouched (the webhook signature lanes stay as-is).
- When a new provider adapter is added, the SAME change must declare
  its capability set — a silent default-open route is never allowed.
- DEC-IDR-PAYMENT-ROUTE stays OPEN (owner): this ADR does not decide
  HOW IDR will be payable, only that the refusal happens before any
  money-critical state is created.
