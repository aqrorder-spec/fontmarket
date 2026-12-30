# Domain Discovery — Localization / Multi-Currency (register row D06)

**Audited SHA:** `88d0ffd` · **Method:** read-only sweep of the tree at that SHA + the owner's SSOT ([docs/architecture/global_architecture_production_readiness_source_of_truth_28_modules.md](../../architecture/global_architecture_production_readiness_source_of_truth_28_modules.md), §12 row 06) + [docs/PRD-v2.2.md](../../PRD-v2.2.md) + docs/ADR/. Extraction by a read-only discovery pass; every headline claim re-read first-hand before this file was written. **Nothing here is a decision:** every proposal is labelled PROPOSED, every new DEC id is PROPOSED, owner approval is NOT GRANTED.
**Work order:** [2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md](../../plans/2026-12-30-wo-28-domain-completion-commerce-e2e-demo-live-site.md) §4.1–§4.2.

## 1. Executive finding

At audited SHA 88d0ffd the tree contains currency PRIMITIVES only — no Localization/Multi-Currency domain. `modules/Localization` does not exist; there is zero FX code (`fx_rate|exchange_rate|rate_snapshot` in app/modules/tests PHP = 0 hits), zero locale negotiation code (`getLocale|setLocale` outside `app/Config/App.php` = 0 hits), and `app/Language/en/` holds only `Validation.php`. What exists is exactly what the master inventory calls "partial money/currency primitives": the shared `Money`/`SupportedCurrencies` allowlist (IDR+USD, owner decision 2026-12-22), the single-currency cart→checkout currency chain, and the Payment provider-capability preflight that refuses PayPal×IDR. LOC-001/LOC-002 (SSOT §2 line 118: versioned `fx_rate_snapshots`, deterministic cache, checkout rate lock) are ABSENT — and the code explicitly forbids inventing them (`app/Common/Money/SupportedCurrencies.php:26-28`: "no exchange-rate source, conversion, or settlement policy is invented here; DEC-008 stays TBD"). Recorded scope: `docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv` row D06 records the CONFLICT — PRD §4.2 lists multi-currency post-MVP, SSOT §11/§12 declares the module mandatory.

## 2. Evidence searched

| Search / artifact | Pattern or path | Hits |
|---|---|---|
| grep code | `fx_rate\|exchange_rate\|rate_snapshot\|rateLock\|FX provider` in `app/ modules/ tests/` (php) | 0 genuine (16 doc-level hits incl. `SupportedCurrencies.php:26-28` disclaimers and docs) |
| grep code | `getLocale\|setLocale` outside `app/Config` | 0 |
| grep code | `timezone\|DateTimeZone` | `app/Config/App.php:61` (`appTimezone = 'UTC'`), `app/Common/Time/SystemClock.php:12` (UTC clock), `modules/Delivery/Domain/Entities/DownloadGrant.php:201` |
| dirs | `app/Language/` | `en/` only, containing `Validation.php` |
| currency chain | `SupportedCurrencies` usage | 21 files (Finance 4 commands + SalesController, Payment capability query, Checkout 2 commands, Catalog pricing controller, Settings catalog, Order, tests `tests/unit/Common/Money/SupportedCurrenciesTest.php` 13 hits) |
| provider route | `modules/Payment/Application/Queries/ProviderCapabilityQuery.php:14-85` | PayPal capability list; "IDR is NOT on" it (line 24) |
| migrations | all 43 migration files listed via find | no `fx_*`, no `locale`, no `translation` table |
| config | `env.example`, `modules/Settings/Config/SettingsCatalog.php:37-40` | `CURRENCIES = SupportedCurrencies::ALL`; no FX/locale config keys |

## 3. Confirmed implementation vs. partial behavior

| What exists | file:line | Owning module | Why it is / is NOT the domain |
|---|---|---|---|
| `SupportedCurrencies::ALL = ['IDR','USD']` + fail-loud gate | `app/Common/Money/SupportedCurrencies.php:45,63-76` | shared kernel (Common) | Currency ALLOWLIST — "not a payment-provider capability set" and explicitly not FX (docblock lines 19-28) |
| `Money` VO (integer minor units, 2-decimal invariant) | `app/Common/Money/Money.php`; ADR-0010 | shared kernel | Money primitive, not conversion |
| Single-currency cart (first item fixes currency; mixed-currency refused) | `modules/Cart/Application/Commands/AddItemToCart.php:31-33,66,98-103`; `ClearCart.php:13` | Cart | Currency carry-through, not selection/conversion |
| Checkout currency gate + drift refusal | `modules/Checkout/Application/Commands/InitiateCheckout.php:98-112`; `ConfirmCheckout.php:61-91,252-254`; `UnsupportedCheckoutCurrency`, `CheckoutCurrencyMismatch` | Checkout | "no silent currency conversion ever happens" (`ConfirmCheckout.php:91,262`) — the opposite of a conversion domain |
| Provider×currency capability preflight | `modules/Payment/Application/Queries/ProviderCapabilityQuery.php:56-85` | Payment | Payment-route preflight (PAY-002), not FX |
| Stored-currency display in views | `app/Views/storefront/catalog/detail.php:75` | Catalog views | Renders persisted code; no conversion or switcher |
| `defaultLocale='en'`, `appTimezone='UTC'` | `app/Config/App.php:44,61` | framework config | Static config; no negotiation, catalog, or fallback |

SSOT control table:

| Control | Status | Evidence |
|---|---|---|
| LOC-001 (prices converted via versioned `fx_rate_snapshots`, deterministically cached) | ABSENT | 0 code hits for `fx_rate`; no table in the 43 migrations; master inventory §2 row 6 "FX persistence zero" |
| LOC-002 (rate locked at checkout so cart/gateway/ledger never diverge in rounding) | ABSENT | `ConfirmCheckout.php:91,262` forbids conversion; no rate column on `checkout_sessions`/`orders` (checked `2026-12-18-060000_CreateCheckoutSessions.php`, `2026-12-18-070000_CreateOrderTables.php:85-97` — only `discount_minor`/`fee_minor`/`tax_minor`) |
| SSOT §5 `LOC-002` in the money path (line 321) | ABSENT | same |
| SSOT §12 row 6 gate (checkout-locked snapshot without ledger rounding drift) | ABSENT | same |

## 4. Proposed bounded responsibilities and non-responsibilities

- Responsibilities (PROPOSED): locale negotiation + message catalogs/fallback; per-locale formatting/timezone; currency selection within the owner-approved set; FX provider port + immutable, versioned `fx_rate_snapshots`; deterministic checkout rate-lock into order totals; rounding policy + ledger reconciliation.
- Non-responsibilities (PROPOSED): provider capability refusal (Payment, `ProviderCapabilityQuery`), cart currency fixing (Cart), coupon validation (Promotion), the allowlist itself (Common/Money, owner-fixed), settlement math (Finance).

## 5. Dependencies and allowed direction

PROPOSED: Localization → shared kernel (Money, Clock, SupportedCurrencies); Checkout/Payment/Finance consume Localization read contracts (rate-lock query, format query); Localization must not call Cart/Order internals (PRD §8.3 rules, lines 661-669).

## 6. Candidate aggregates / entities / state machines

- `FxRateSnapshot` (immutable, versioned: base, quote, rate, source, fetched_at, valid_from/until) — append-only, per SSOT wording "tabel kurs ter-versi".
- `LocaleCatalog` (locale, namespace, key, value, fallback chain).
- Checkout `RateLock` value (PROPOSED placement: inside the checkout/order totals snapshot, not a separate mutable aggregate).

## 7. Candidate commands / queries / events / contracts

- Commands: `IngestFxRateSnapshot`, `LockCheckoutRate`. Queries: `ResolveActiveRate(currency, at)`, `ResolveLocale(request)`, `FormatMoney`.
- Events: `FxRateSnapshotRecorded` (PROPOSED) via existing `OutboxInterface::append` (`app/Common/Contracts/OutboxInterface.php:25`). Must reuse, never redefine: `Common\Money\Money`, `Common\Money\SupportedCurrencies::assertSupported`, `Common\Time\Clock`. Existing money-carrying events that stay frozen: `modules/Order/Domain/Events/OrderPaid.php` (payload `currency`, `total_minor` — lines 20-23) and `modules/Checkout/Domain/Events/CheckoutConfirmed.php`.

## 8. Persistence ownership, migrations, constraints

- PROPOSED: `fx_rate_snapshots` (UNIQUE(source, base, quote, valid_from)), append-only, no UPDATE; `locale_messages` (UNIQUE(locale, namespace, key)). Rate-lock extension point: new nullable columns on `checkout_sessions`/`orders` ONLY after the Schema Contract Matrix review (WO §5.1 rule 9).
- Existing tables that must NOT be duplicated: `carts`/`cart_items` (currency owner at cart stage), `checkout_sessions` (session currency + `discount_minor`/`fee_minor`/`tax_minor`), `orders`/`order_items` (totals), `ledger_accounts`/`ledger_entries` (Finance settlement, `account_key` UNIQUE per `modules/Finance/Database/Migrations/2026-12-23-090000_AddFinanceIdempotencyAnchors.php:16-17,90`), `coupons`/`coupon_redemptions`.

## 9. Authorization, scope, abuse controls, audit, retention

- `app/Common/Authorization/Permissions.php` has no localization constants (26 constants scanned, lines 17-60). PROPOSED: `admin.localization.manage` (rate ingestion/locale edit) — NEW.
- Audit via existing `AuditWriterInterface` (`app/Common/Contracts/AuditWriterInterface.php:27-32`); rate-snapshot ingestion is an auditable sensitive action (NEW usage).
- Abuse controls (PROPOSED): currency param always validated by `SupportedCurrencies::assertSupported` (already the pattern at `InitiateCheckout.php:111`); rate source authentication; stale-rate rejection — policy-gated, never invented (WO §4.1: "Never invent an FX source or conversion policy").
- Retention of snapshots: PROPOSED append-only forever or owner-defined purge — decision needed.

## 10. User-facing / admin workflows and failure states

Locale/currency switcher on storefront (deterministic resolve); checkout locks rate at confirm (`ConfirmCheckout`), gateway and ledger reuse the locked values; failure states (PROPOSED): unsupported currency 422 (exists today via `UnsupportedCheckoutCurrency`), provider×currency refusal (exists via `UnsupportedCurrency::forProvider`, `ProviderCapabilityQuery.php:85`), stale/missing snapshot → fail-closed (no silent fallback — WO §5.1 "No silent fallback for money").

## 11. Business decisions needed

| Policy | DEC reference |
|---|---|
| Default currency | existing `DEC-008` (`docs/PRD-v2.2.md:1586`; still TBD; marked TBD in code at `SupportedCurrencies.php:27-28`, `AddItemToCart.php:33`) |
| IDR payment route (PayPal unsupported) | existing `DEC-IDR-PAYMENT-ROUTE` (master inventory §5) |
| FX source, freshness, conversion/rounding policy; supported locales | PROPOSED `DEC-022` (FX source & conversion policy) + PROPOSED `DEC-023` (supported locales & formatting) — neither exists in the register (`docs/PRD-v2.2.md:1579-1598` ends at DEC-020) |

## 12. MVP / post-MVP recommendation

Recorded CONFLICT first: `docs/PRD-v2.2.md` §4.2 line 240 lists "Multi-currency dan gateway internasional tambahan" as post-MVP, while SSOT §11/§12 makes module 6 mandatory with the `CI-GATE-001` schema gate; `docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv` row D06 records this exact conflict unresolved. Recommendation (PROPOSED): owner reconciles the horizon first; the money primitives already fail closed, so the safe pre-decision posture is the current one (IDR/USD only, no conversion). No FX/locale build without DEC-008 + DEC-IDR-PAYMENT-ROUTE + DEC-022/023. `owner approval status: NOT GRANTED`.

## 13. Test strategy

Unit: rounding/money math per ADR-0010, locale fallback chain. DB integration: `fx_rate_snapshots` append-only + version selection, migration parity. Cross-module: cart→checkout→order→ledger all carry the identical locked rate/currency (no drift). Concurrency: parallel checkout confirmations share one snapshot (idempotent lock). Security: currency-param fuzzing against the allowlist; no PII in locale analytics. Browser smoke: language/currency switch deterministic (SSOT §11 smoke 1). Existing lanes to extend: `tests/unit/Common/Money/SupportedCurrenciesTest.php`, checkout feature tests.

## 14. DO NOT IMPLEMENT

- Do NOT invent an FX source, rate freshness, or rounding rule (explicitly forbidden: `SupportedCurrencies.php:26-28`, WO §4.1, master inventory row 6 owner gap).
- Do NOT re-implement the currency allowlist or provider capability refusal in a new module (Common/Money and Payment own them).
- Do NOT convert silently anywhere in cart/checkout/payment (code already refuses: `ConfirmCheckout.php:91,262`).
- Do NOT treat PayPal's currency list as the marketplace set (scope guard, `SupportedCurrencies.php:19-25`).
- Do NOT duplicate `ledger_accounts` settlement math.

---

SCOPE CLASSIFICATION: OWNER_DECISION_REQUIRED — only money primitives exist (LOC-001/002 ABSENT, FX persistence zero), multi-currency is recorded post-MVP in PRD §4.2 while the SSOT mandates the module, and DEC-008 / DEC-IDR-PAYMENT-ROUTE plus an FX-source decision gate any build.
