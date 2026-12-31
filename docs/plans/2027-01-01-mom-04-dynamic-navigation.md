# MOM-04 — dynamic navigation (SPEC / PLAN / SDD)

**Source:** the continuing MOM batch series ("lanjut" after MOM-01..03 closed at `79ab017`). The owner SSOT §13 TDD sequence: **MOM-04 — dynamic navigation**: "Register settings pages with required capabilities and permissions. Test navigation projection and direct route/API access in both modes." Acceptance rows this batch answers: **A-01** (single-mode navigation: shared groups only, permission-filtered), **A-02** (multi-mode navigation: seller groups appear only when enabled/authorized), **A-03** (hidden seller menu, direct endpoint call → denied — the seller-side half lands with the SubmitApplication guard). It also CLOSES the recorded browser-smoke finding **F-14** ("no link reaches the creator area from the account page or the primary navigation — the area is reachable by URL only") exactly the way the smoke policy anticipates: the day the control appears, the known-fail lane is replaced by a real check.

**Entry state (first-hand):** `main` HEAD `79ab017` (docs; CI `53054246506` success, sync `53054291928` success — every gate step green). Toolchain live (static PHP 8.4.13 + SQLite). The MOM spine (ADR-0038) is in place: code-defined capability registry (7 keys), 4 tables with the v1 MULTI_VENDOR seed, resolver/guard/publisher, the DecideApplication exemplar, kernel bindings with the FailClosedMarketplace fallback.

## 0. SPEC (from the SSOT's own mandates)

1. **Page registry (code-defined, §4.1 discipline):** `MarketplacePageRegistry` in the Settings domain registers the SELLER-surface pages with each page's required capability key and permission — inventorying the REAL routes (no invented pages):
   - `/creator/apply` → `seller_onboarding` + `creator.self.read` (Creator module route)
   - `/creator/store` → `seller_management` + `creator.self.read`
   - `/creator/payout` → `seller_payout` + `finance.payouts.request`
   - `/creator/products` → `seller_product_submission` + `catalog.products.view-own` (Catalog module route)
   - `/creator/assets` → `seller_product_submission` + `assets.upload` (Asset module route)
   Load-time validation: every page's capability key is registered; routes/labels non-empty.
2. **Navigation projection (§5 Navigation / §13 MOM-04):** `ProjectSellerNavigation` resolves each page's capability via ONE batched `decideMany()` call (the SSOT performance note: "Resolve a page's capability set in a batch... Do not execute one query per capability/menu item"), then filters by the actor's permission snapshot. Guests and permissionless actors see nothing; disabled capabilities hide their pages; the projection is UX ONLY — endpoints keep enforcing (the guards).
3. **Cross-module contract (ADR-0011/0012 pattern):** `Common\Contracts\MarketplaceNavigationInterface::sellerEntries(ActorContext): list<NavigationEntry>` with the typed `Common\Marketplace\NavigationEntry` VO (key/label/href). Kernel binding `marketplaceNavigation()`; fallback `HiddenMarketplaceNavigation` (a pruned deployment hides the seller nav — hiding is never enforcement, the guards fail closed where wired).
4. **The F-14 surface:** the Identity account profile page renders the seller entries when non-empty — the ONLY visible change under the interim seed (a creator actor gains the creator-area links; buyers/guests: zero change). The shared storefront nav (Browse/Collections/Categories/Search/Library/Cart) stays static in the layout — shared surfaces are unconditional per the SSOT ("shared domains do not depend on seller UI"), so guests see exactly what they see today.
5. **A-03 seller-side half:** `SubmitApplication` gains the `seller_onboarding` capability guard BEFORE its authorization check (the DecideApplication half landed in MOM-03) — a platform-level OFF stops onboarding at BOTH ends, typed refusal, no row written.

### Non-goals (recorded, not silently dropped)

- MOM-05/06 (transitions) + MOM-07 (cache/events propagation) + MOM-08 (full regression) — their own batches.
- No admin/HTTP surface for the publisher; no menu enforcement claims (the SSOT: "Hiding navigation does not bypass endpoint enforcement" — the guards are the enforcement).
- The shared storefront nav stays static (zero visual change for guests/buyers under the seed).

## 1. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Kernel: NavigationEntry VO + MarketplaceNavigationInterface + HiddenMarketplaceNavigation + kernel binding | unit lanes |
| 2 | Settings domain: MarketplacePage + MarketplacePageRegistry (5 real pages, load-time validation) + ProjectSellerNavigation (batched) | unit lanes (registry + stub-resolver projection incl. the single-decideMany assertion) |
| 3 | Identity ProfileController consumes the kernel binding; account profile view renders the entries | feature lanes (creator sees links; buyer none; F-14 closed) |
| 4 | Creator SubmitApplication guard seam + call-site updates | enforcement lanes (refusal before authz; unchanged under the seed) |
| 5 | Smoke scenario: the F-14 known-fail lane becomes a real check | smoke green in CI |
| 6 | Full local suite (the two calibrated deltas only) + push + CI/Smoke/Docs-sync verified first-hand | every step green |
| 7 | Docs: inventory §20, SDD ledger row (ADR-0039), register D28 note, PROGRESS, MEMORY lessons; agent memory | validators green |

## 2. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| Projection scope = SELLER pages only | 5 real routes | shared surfaces are unconditional per the SSOT; zero visual change for guests/buyers under the seed |
| Contract in `Common\Contracts`, typed NavigationEntry in `Common\Marketplace` | the kernel-contract pattern | Identity (the consumer) must not import Settings internals |
| Fallback `HiddenMarketplaceNavigation` returns `[]` (not a throw) | hiding is UX, never enforcement | the guards fail closed where wired; a pruned deployment must not 500 every page render on a missing nav seam |
| ONE `decideMany()` per projection | the SSOT performance note | no per-menu-item queries; one resolver pass over the distinct capability keys |
| F-14 closed via the account page (not the primary nav) | the finding's own surface | the smoke's check pattern reads the account page; the primary nav stays exactly as today |
| SubmitApplication guard BEFORE authz | the capability gate precedes permission (the MOM-03 exemplar order) | a platform-level OFF is authoritative for every actor |
| Zero migrations | page registry is code (§4.1) | PK/FK audit: N/A — no schema path this batch |

## 3. Acceptance criteria

- [ ] Unit lanes: registry validation (unknown capability rejected; every page carries key/label/href); projection with a stub resolver (enabled+permission → visible; capability off → hidden; permission missing → hidden; guest → empty; EXACTLY ONE decideMany call carrying the distinct keys).
- [ ] Integration lanes over the seeded schema: creator actor sees the 5 entries under v1; buyer sees none; SINGLE_VENDOR posture → none; seller_onboarding override-off → the apply entry disappears while products/assets stay.
- [ ] Feature lanes: the account page HTML carries the creator links for a creator actor (F-14 CLOSED); SubmitApplication refuses with the typed CapabilityException when seller_onboarding is off (no row, no audit, no outbox) and is unchanged under the seed.
- [ ] Smoke: the creator journey's F-14 lane converted from known-fail to a passing check; all other journeys unchanged.
- [ ] Full local suite green (only the two calibrated toolchain deltas); CI + Smoke + Docs Audit Sync green at the batch head, read first-hand.
- [ ] Zero migrations (PK/FK posture unchanged); no owner gate closed; the packet's 36 rows untouched.
