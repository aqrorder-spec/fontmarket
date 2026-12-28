# PM-AUD-01 — Per-Module Deep Audit: Cart / Checkout / Order (the money-path pre-payment trio)

**Repository:** `aqrorder-spec/fontmarket` · **Branch:** `main` · **Audited HEAD:** `5b13798` (Waves C+D ledger closure; code tree identical to `e39cff6`, proven by diff)
**Work order:** the user's "audit permodul lanjutan sebelum implementasi" (2026-12-28) — the per-module deeper-audit continuation before any P0-domain implementation batch. Plan [docs/plans/2026-12-28-per-module-audit-01-cart-checkout-order.md](../../plans/2026-12-28-per-module-audit-01-cart-checkout-order.md).
**Mandate:** master inventory §2 rows 10 / 13 / 14 — the trio whose "full-matrix audit" Wave D delivered only as a coverage snapshot (the standing per-module work item per the master inventory §Method). Wave D baseline re-verified first-hand this batch: Cart 51 / Checkout 79 / Order 56 test methods (unit+feature+integration).
**Code evidence floor:** CI 52302164658 @ `e39cff6` (Tests 2135/9707 + 37 env-gated skips, Security 260/834, MysqlConcurrency 37/2291, migrations:gate 3× PASSED) — docs-only diff proven. Batch-start continuation recovery: the Waves C+D final push `5b13798` pair verified first-hand (CI 52310071277 docs-only SUCCESS + Docs Audit Sync 52310127321 SUCCESS).
**Method:** full recursive first-hand read of the three module trees at `5b13798` (Cart 31 files / Checkout 37 / Order 48): every route → validation → application command → domain invariant → repository SQL → migration → test mapping; the mysql-concurrency suite membership mapped; the scheduler registrations verified in `app/Config/Tasks.php`. **Nature:** read-only audit + remediation planning; zero implementation; zero code/schema/workflow paths changed; PK/FK posture re-verified unchanged from the migration files (§4 per module).
**Verdict vocabulary:** VERIFIED (first-hand positive evidence) · FINDING (a defect/exposure with severity + remediation checkpoint) · EVIDENCE GAP (a claim that lacks its proving lane) · NOTE (bounded observation, no action required).

---

## Module 1 — Cart (master inventory row 10)

### 1.1 Inventory (first-hand)

| Surface | Evidence (file:line) |
|---|---|
| Routes (5, session filter) | modules/Cart/Config/Routes.php:37-42 — GET /cart, POST /cart/items, POST /cart/items/{id}/quantity, POST /cart/items/{id}/remove, POST /cart/clear; `filter => 'session'` on the group; CSRF via the global csrf filter + csrf_input() forms |
| Validation (presentation) | modules/Cart/Presentation/CartController.php:191-219 — bounds sourced from CartRules (`less_than_equal_to[QUANTITY_MAX]`; `is_natural` allows 0 = the delete signal on the update lane) |
| Commands | AddItemToCart (137), UpdateItemQuantity (64), RemoveItemFromCart (47), ClearCart (48), CleanupExpiredCarts (57) — exactly one app service per action |
| Queries | CartReadQuery (183) — live price revalidation per read |
| Domain | Cart/CartItem entities (94/101), 5 typed exceptions; QUANTITY_MIN/MAX + CART_TTL + CLEANUP_BATCH single-sourced in CartRules (TBD-marked where PRD-silent) |
| Repositories | DatabaseCartItemRepository (287), DatabaseCartRepository (172), CartProductProjection (89) |
| Migration | 2026-12-18-050000_CreateCartTables.php — 2 tables (§1.4) |
| Scheduler | app/Config/Tasks.php:53 — `cart:cleanup` daily 03:00 |
| Tests | 51 methods: 4 unit files (29) + CartAccessTest feature (8) + DatabaseCartRepositoryTest integration (14) |

### 1.2 VERIFIED lanes (first-hand)

1. **No stored price anywhere (CHK-002):** the migration carries no price columns (cart_items: id, cart_id, product_id, license_option_id, quantity, timestamps); AddItemToCart accepts identifiers + quantity only; the read side resolves prices LIVE per distinct product through the frozen Catalog seams (CartReadQuery:71-118 — identityMap + activeOptionsForProduct) and revalidates every row (stale lines surface `inactive` with NULL price, never silently priced; lanes testUnpublishedProductSurfacesAsInactiveRow / testDeactivatedOptionSurfacesAsInactiveRow / testCurrencyDriftSurfacesAsInactiveRow / testUnpricedProductSurfacesAsInactiveRow).
2. **IDOR scoping:** DatabaseCartItemRepository::findItemWithCart (44-56) joins carts and filters `carts.user_id = $userId` — a foreign item is indistinguishable from a missing one (no existence oracle); the commands re-verify with `authorizer->requireOwnership($userId)`; feature lane testBuyerCannotMutateAnotherUsersCartItem + unit testActorCannotUpdateAnotherUsersCart.
3. **Quantity floors single-sourced:** CartRules::QUANTITY_MIN/MAX consumed by BOTH the presentation validation (CartController:203-218) and the domain floor (AddItemToCart:72-74; UpdateItemQuantity:36-38) — no drift possible.
4. **TTL cleanup correctness (CART-001 remediated, first-hand):** deleteOlderThan re-checks staleness INSIDE the transaction (DatabaseCartRepository:106-121 — `staleCartIds($cartIds, $before)` re-selection + delete statements carrying the same cutoff predicate); integration lane testACartRefreshedBetweenScanAndDeleteIsNotDeleted proves the scan→delete race closed; bounded batches (CLEANUP_BATCH 100, loop while full batch); idempotent (testCleanupIsIdempotent / testDeleteOlderThanIsIdempotent).
5. **Cart invariant maintenance:** every item mutation refreshes the parent cart's updated_at (touchCart, DatabaseCartItemRepository:280-286 — the TTL clock stays honest) and resets carts.currency when the cart empties (delete:183-199 via the prefixed NOT EXISTS subquery; deleteForCart:222-227); integration lanes testDeleteResetsCartCurrencyWhenCartEmpties / testDeleteForCartClearsItemsAndCurrency.
6. **One cart per user:** carts.user_id UNIQUE; findOrCreateCreatesExactlyOneCartPerUser lane; currency resolved from the first item, single-currency cart with the CurrencyMismatch refusal on drift (testForeignCurrencyItemIsRejected).
7. **Analytics seam best-effort:** cart.item_added recorded AFTER the write, failures logged-and-swallowed (AddItemToCart:122-133) — the mutation result is never affected.

### 1.3 FINDING — PM1-CART-01 (P3): the quantity upsert is a stale-read read-modify-write; the concurrency lane does not exist

- **Evidence:** DatabaseCartItemRepository::upsertQuantity (95-132) — the existing-row read `findByTriple($cartId, …)` runs at line 97 OUTSIDE/BEFORE the transaction opened at line 99; the update branch then writes `min($existing->quantity + $quantity, max(1, $cap))` (line 117) from that stale read. The insert branch is guarded only by the UNIQUE (cart_id, product_id, license_option_id) key.
- **Exposure (two shapes):** (a) **lost-update** — two parallel adds of the same triple both read quantity Q, each writes Q+d; one merge is lost (the cap invariant survives — each write individually ≤ 99 — but the merge semantics do not); (b) **first-add collision** — two parallel first-adds both read `existing === null`, both INSERT; the second dies on the triple UNIQUE with a raw duplicate-key exception that the controller renders as the generic "Adding the item failed. Please try again." (CartController:87-93) — fail-closed, never corruption, but not the merge the buyer invoked.
- **Why it matters for row 10:** the master inventory agent-side column literally names "atomic quantity upsert … MySQL/MariaDB concurrency/EXPLAIN evidence" — the mysql-concurrency suite membership (9 files: Expiry/FinancialScale/Payout/RefundAllocation/Refund/RefundInitialLease/ResetPassword/Settlement/VerifyEmail) has NO cart lane; the upsert's atomicity claim is unproven on the real database, and the stale-read shape is a genuine (bounded-impact, single-buyer-surface) defect class.
- **Remediation checkpoint (a separate code-carrying batch class):** re-shape upsertQuantity as a single-statement conditional upsert (MySQL `INSERT … ON DUPLICATE KEY UPDATE quantity = LEAST(quantity + :d, :cap)` with the SQLite test lane's portable twin, or a transaction-wrapped conditional `UPDATE … WHERE quantity + :d <= :cap` + fallback insert with duplicate-key catch), plus a `CartUpsertConcurrencyTest` mysql-concurrency lane (two parallel adds of the same triple: exactly ONE row, quantity = the merged value, no exception surfaced).
- **Severity rationale P3:** single-user resource (the racing writers are the same buyer on two tabs/devices); no stored money (prices resolve live); the UNIQUE key already prevents duplicate rows. Correctness-of-merge + buyer-visible error shape only.

### 1.4 PK/FK posture (read-only, from the migration file)

carts: PK id BIGINT UNSIGNED AI · UNIQUE user_id · FK user_id→users.id (default RESTRICT) · currency CHAR(3) NULL. cart_items: PK id BIGINT UNSIGNED AI · UNIQUE (cart_id, product_id, license_option_id) (the merge key) · KEY cart_id · FK cart_id→carts.id, product_id→products.id, license_option_id→product_license_options.id (all RESTRICT). down() drops items before carts (FK order). Matches the schema-contract manifest assertions (75 tables / 64 PK / 61 UNIQUE / 98 FK, known_gaps []). **Zero migration paths changed this batch.**

### 1.5 Module verdict

Cart = **PRESENT — CI EVIDENCE**, negative-path matrix solid (13 negative-flavored lanes), one P3 finding (PM1-CART-01) + its proving-lane gap; remediation is one bounded code-carrying batch away. Master inventory row 10's audit half closes with this document; the concurrency-evidence half remains open until the remediation batch lands.

---

## Module 2 — Checkout (master inventory row 13)

### 2.1 Inventory (first-hand)

| Surface | Evidence (file:line) |
|---|---|
| Routes (7, session filter) | modules/Checkout/Config/Routes.php:37-69 — POST /checkout/sessions (start); POST sessions/{ref}/confirm **+ extra `ratelimit:10,60` filter** (line 45); POST sessions/{ref}/coupon + /coupon/remove; POST sessions/{ref}/abandon; GET /checkout/{ref} + /return |
| Validation | CheckoutController (558) — the house pattern (one app service per action; domain refusal → flash; infrastructure failure → generic flash + error log) |
| Commands | InitiateCheckout (197), ConfirmCheckout (503), ApplyCouponToCheckout (148), RemoveCouponFromCheckout (103), AbandonCheckout (73) |
| Query | CheckoutSessionQuery |
| State machine | CheckoutSessionStatus MAP: initiated→[confirmed, abandoned, failed]; confirmed→[completed, abandoned]; completed/abandoned/failed terminal (CheckoutSessionStatus:52-58) — drift-locked by CheckoutSessionStatusTest |
| Entity | CheckoutSession (336) — money/identity columns immutable after insert; only status/order_id/payment_attempt_ref/coupon_code + display totals mutate |
| Repository | DatabaseCheckoutSessionRepository (189) — updateStatus is the CONDITIONAL transition (§2.2) |
| Migrations | 2026-12-18-060000_CreateCheckoutSessions + 140000_AddCheckoutOrderFk (raw DDL named constraint) + 2026-12-21-164500_AddCouponCodeToCheckoutSessions |
| Scheduler | app/Config/Tasks.php:63 — `checkout:expire-sessions` every 15 min |
| Tests | 79 methods (unit+feature+integration) |

### 2.2 VERIFIED lanes (first-hand)

1. **The confirm path is the audited money machine (multi-wave, re-verified at this HEAD):** ConfirmCheckout:160-388 — permission floor CHECKOUT_EXECUTE → buyer-scoped load (findByRefAndBuyer = the IDOR guard; foreign ref ≡ unknown ref) → TransitionGuard initiated→confirmed (double-submit guard) → LIVE revalidation + re-pricing of every snapshot line (400-473: unpublished/absent/unpriced lines DROPPED, live-currency drift fails loud CheckoutCurrencyMismatch, snapshot prices never trusted) → MKT live coupon re-evaluation with the F-03 explicit funding-source refusal (231-243) → the ADR-0025 payment-route capability preflight BEFORE the order row exists (254-278: unsupported route = PaymentRouteRefused, no orphan pending_payment order) → guarded placement with idempotency key = the session's initiation key (282-293) → guarded payment initiation with the SAME key (PAY-001: retry replays the same order + same payment attempt) → **AtomicTransaction three-valued-commit** (335-378: conditional `updateStatus(WHERE status = initiated)` with the 0-rows typed failure, coupon redemption row inside the boundary with the CouponExhausted rollback, outbox append inside the boundary).
2. **The conditional transition (CHK-001 wave-3 lane, present at this HEAD):** DatabaseCheckoutSessionRepository::updateStatus (107-141) — `WHERE id = ? AND status = expectedFrom`, affected-rows verdict; a session raced past the expected state moves NOTHING.
3. **Money floors:** Money::fromMinor on subtotal+total at confirm (251-252); entity constructor rejects negative minors + discount > subtotal (CheckoutSession:72-84); DISCOUNT/FEE/TAX_MINOR_DEFAULT = 0 with TBD markers (DEC-010/008).
4. **Expiry scheduler correctness:** ExpireCheckoutSessionsCommand — listExpired selects only actionable statuses with `expires_at < now` (repo 146-171, deterministic order, bounded), per-row TransitionGuard BEFORE the write, raced rows skipped-never-crashed; idempotent by construction (status never re-enters selection). Scheduler registered every 15 min (Tasks.php:63). Abandoning a CONFIRMED session deliberately does NOT touch its order — the Order module's own `order:expire` closes stranded pending_payment orders (separate machines, both TTLs TBD-marked).
5. **Route-level rate limit on the money action:** confirm carries `ratelimit:10,60` on top of the session filter (Routes.php:45) — an abuse-control belt on the order-creating POST.
6. **Idempotency key lifecycle:** fresh OpaqueId per initiation (InitiateCheckout:135-136), UNIQUE constraint; the key doubles as the PlaceOrder key AND the payment initiation key — one session = one order = one payment attempt.

### 2.3 NOTE/FINDING — PM1-CHK-01 (P4, hardening note): the coupon attach/detach writes are not state-guarded at the SQL level

- **Evidence:** DatabaseCheckoutSessionRepository::updateCoupon (146-160) and clearCoupon (163-173) are plain `model->update()` writes with no `WHERE status = 'initiated'` predicate — the docblock contract "apply lane ONLY (initiated status)" is enforced by the calling command's pre-check, not by the write itself.
- **Exposure:** a coupon apply racing a confirm can land `coupon_code`/`discount_minor`/`total_minor` on a row whose status just left initiated. Money impact: NONE — the confirm path re-evaluates the coupon LIVE through the Promotion seam and records the funded snapshot on the ORDER (the session's display columns are informational); a session past initiated is not re-confirmable (the conditional transition refuses). Residual exposure is bounded to display staleness on a dead session.
- **Remediation checkpoint (hardening lane in a future code-carrying batch):** carry the status predicate into updateCoupon/clearCoupon (`WHERE status = 'initiated'`, affected-rows verdict mirroring updateStatus) — cosmetic consistency, not a money fix. Recorded so the next Checkout touch batch picks it up.

### 2.4 EVIDENCE GAP — PM1-COV-01(a) (P3): no checkout-session-expiry concurrency lane

The mysql-concurrency suite has no checkout lane (9 files, none Checkout). The conditional update makes a double-transition impossible BY CONSTRUCTION, but the "expiry sweep × concurrent confirm" claim has no real-database proving lane. A bounded `CheckoutExpiryConcurrencyTest` (two concurrent expiry sweeps over the same expired session → exactly one move; an expiry sweep racing a confirm → exactly one winner) would close it. Belongs to the same remediation class as PM1-ORD-01 (§3.3).

### 2.5 PK/FK posture (read-only, from the migration files)

checkout_sessions: PK id BIGINT UNSIGNED AI · UNIQUE session_ref · UNIQUE idempotency_key (the placement-replay anchor) · KEY buyer_id · KEY status · FK buyer_id→users.id (RESTRICT) · money INT UNSIGNED minor columns · order_id BIGINT NULL added by 140000_AddCheckoutOrderFk via RAW DDL with the NAMED constraint `fk_checkout_sessions_order` (CI4 4.x has no post-create addForeignKey API; idempotent re-run by constraint name) · coupon_code added 2026-12-21. **Zero migration paths changed this batch.**

### 2.6 Module verdict

Checkout = **PRESENT — CI EVIDENCE** with the deepest prior audit coverage of the trio (TXN-001/PAY-001/PAY-002/MKT-001/F-03 lanes all re-verified present at this HEAD); one P4 hardening note + one P3 evidence gap; DEC-009 (guest checkout) and both TTL values stay TBD owner decisions. Master inventory row 13's audit half closes with this document.

---

## Module 3 — Order (master inventory row 14)

### 3.1 Inventory (first-hand)

| Surface | Evidence (file:line) |
|---|---|
| Routes (2, session filter) | modules/Order/Config/Routes.php:31-36 — GET /orders (index), GET /orders/{segment} (detail); buyer account surface only (AUTH-004) |
| Commands | PlaceOrder (268), MutateOrderStatus (395: markPaid / markPaymentFailed / markCancelled / markExpired / markRefundPartial / markRefundFull / markDisputed / markFulfilled / markCompleted), ExpireOrdersCommand (146) |
| Queries | OrderQuery, OrderSnapshotQuery |
| State machine | OrderStatus MAP: pending_payment→[paid, expired, cancelled, payment_failed]; paid→[fulfilled, completed, partially_refunded, refunded, disputed]; fulfilled→[completed]; partially_refunded→[refunded]; refunded/completed/expired/cancelled/payment_failed/disputed terminal (OrderStatus:60-71) — drift-locked by OrderStatusTest |
| Entity | Order (224) — server-minted OrderNumber; the money/identity snapshot immutable after placement |
| Repositories | DatabaseOrderRepository (264), DatabaseOrderItemRepository (95), DatabaseOrderStatusHistoryRepository (48) |
| Scheduler | app/Config/Tasks.php:59 — `order:expire` every 5 min |
| Tests | 56 methods (unit+feature+integration) |

### 3.2 VERIFIED lanes (first-hand)

1. **Invariant 4 (totals re-validation) is total:** PlaceOrder::validateTotals (188-267) — non-negative every money field, quantity ≥ 1, per-line arithmetic `expectedLineTotal = (unit − discount + fee) × quantity`, subtotal = Σ(unit × quantity), order total = subtotal − discount + fee + tax, PLUS the SupportedCurrencies marketplace allowlist gate on the persisted currency (210-216 — the owner decision 2026-12-22 IDR/USD enforced server-side at placement).
2. **Idempotent placement (the graceful path):** PlaceOrder:75-90 — `findByIdempotencyKey` pre-check returns the ORIGINAL OrderCreationResult with `replayed = true`; the UNIQUE(idempotency_key) constraint is the belt beneath it (finding §3.3).
3. **Every status move is ONE atomic three-valued-commit:** MutateOrderStatus::transact (354-394) — conditional `updateStatus(WHERE status = expectedFrom)` with the 0-rows typed InvalidTransitionException (ORD-001 wave-3 lane, present at this HEAD: 371-380), history append + outbox event + audit row all inside AtomicTransaction; ONLY status (+ paid_at on markPaid) mutates — the committed money/identity snapshot is frozen.
4. **The full transition set is faithfully encoded:** MAP (60-71) matches every mark* method exactly; markDisputed = the paid→disputed edge only (the Wave B §4 bounded vocabulary); terminals accept no outgoing edge (isTerminal).
5. **Expiry × settlement concurrency IS covered (the trio's one existing real-DB concurrency evidence):** tests/mysql-concurrency/ExpiryConcurrencyTest — settlement against an expired order lands in the recovery case; simultaneous expiry+settlement resolves to exactly one outcome; an expiry sweep against an in-flight settlement resolves as the guard skip. Plus the Refund/RefundAllocation/Payout/Settlement family covers the post-paid money lanes (the FIN-CP02 evidence chain).
6. **Placement boundary completeness:** order + items + initial history row (from NULL → pending_payment) + OrderCreated outbox + audit row in ONE transaction (PlaceOrder:118-159); ownership-only enforcement with the bare-CLI refusal (167-181).

### 3.3 FINDING — PM1-ORD-01 (P3): the placement idempotency check is check-then-insert; no placement concurrency lane exists

- **Evidence:** PlaceOrder:76-90 — the replay check reads by idempotency key, then (91-159) inserts. Two concurrent confirms that both pass the checkout session's status gate (both read `initiated` before either persists) can both miss the pre-check and both INSERT; the second dies on UNIQUE(idempotency_key) with a raw DB exception. Correctness is protected (NEVER a second order — the constraint is the hard floor); the buyer sees the generic persistence failure and the retry lands on the graceful replay path. The same shape as PM1-CART-01(b): UNIQUE-constraint fail-closed, not race-atomic graceful degradation.
- **The proving-lane gap:** the mysql-concurrency suite covers expiry×settlement/refunds/payouts — no placement/replay lane. A bounded `OrderPlacementConcurrencyTest` (two parallel placements of the SAME idempotency key → exactly ONE order row + exactly one result with `replayed = true` or a typed DuplicateKey translation, never an unbounded exception) closes it.
- **Remediation checkpoint (a code-carrying batch class):** catch the duplicate-key violation on the UNIQUE inside the placement boundary and translate it to the same replay read (SELECT by key → return OrderCreationResult(replayed: true)); add the concurrency lane above. Until then the constraint holds the invariant — this is a UX/typed-failure hardening, not a correctness hole.

### 3.4 PK/FK posture (read-only, from the migration files)

orders: PK id BIGINT UNSIGNED AI · UNIQUE order_number (server-minted) · UNIQUE idempotency_key · KEY buyer_id · KEY status · KEY (status, paid_at) (the expiry sweep's composite) · FK buyer_id→users.id. order_items: PK id · KEY order_id · FK order_id→orders.id, product_id→products.id, creator_id→users.id, license_option_id→product_license_options.id, **asset_version_id→asset_versions.id** (the checkout-time asset pin, FK-enforced cross-module). order_status_history: PK id · KEY (order_id, created_at) · FK order_id→orders.id + actor_id→users.id (nullable actor — system moves). coupon_config_snapshot added 2026-12-21 (JSON, NULL until Checkout fills). **Zero migration paths changed this batch.**

### 3.5 Module verdict

Order = **PRESENT — CI EVIDENCE**; the refund/dispute/expiry interactions carry the FIN-CP02 + financial-P0/P1/P2 remediation lineage (re-verified: the conditional CAS + atomic boundaries are present at this HEAD); one P3 finding (PM1-ORD-01) with its proving-lane gap. Master inventory row 14's audit half closes with this document.

---

## 4. Cross-module conclusions (the trio as one money path)

1. **The money discipline holds end-to-end (first-hand):** cart stores no prices → checkout re-prices live at confirm (snapshot prices never trusted; currency drift fails loud) → placement re-validates ALL arithmetic + the currency allowlist → the committed order snapshot is immutable → every later move is a conditional-CAS atomic boundary. The browser never sends a price at any hop.
2. **The shared defect class is "UNIQUE-constraint fail-closed instead of race-atomic graceful path"** (PM1-CART-01 + PM1-ORD-01): both are single-actor-surface races where the constraint prevents corruption and the buyer gets a generic error instead of the merge/replay the situation deserves. One remediation batch class (conditional upsert + duplicate-key translation + the new mysql-concurrency lanes) closes both; PM1-CHK-01 (status predicate on coupon writes) can ride the same batch.
3. **Coverage asymmetry confirmed:** the money-POST-confirm lanes (settlement/refund/payout/expiry×settlement) carry real-DB concurrency evidence; the money-creation lanes (cart upsert, order placement, checkout session expiry sweep) do not. The gap statement is precise: the mysql-concurrency suite's 9 files cover NONE of the trio's creation lanes.
4. **Scheduler posture:** all three TTL/expiry lanes registered (cart daily 03:00 / checkout every 15 min / order every 5 min); all three commands are guarded + idempotent by construction (verified in their code this batch).
5. **Decision register posture unchanged:** DEC-008 (cart mixed-currency/TTLs TBD), DEC-009 (guest checkout), DEC-010 (fee/discount defaults 0), DEC-012 (dispute/refund policy), DEC-013 (license template version TBD on the snapshot) — all still TBD-marked in code; nothing was invented.

## 5. Remediation sequencing (recommended order, not owner approval)

1. **PM1-REM-01 (one code-carrying batch, TDD RED/GREEN):** PM1-CART-01 + PM1-ORD-01 + PM1-CHK-01 + the new mysql-concurrency lanes (CartUpsertConcurrencyTest, OrderPlacementConcurrencyTest, CheckoutExpiryConcurrencyTest) — every money-creation lane gets its real-DB proving lane; PK/FK audit per the standing mandate (zero migration paths expected).
2. Then the per-module audit series continues: **PM-AUD-02 = License + Delivery** (the §2 rows 18/19 whose full-matrix audits remain), then the deeper Catalog/Search/Engagement/Analytics per-module rows (2/3/4/25), then Identity/Creator/Promotion/Admin/Notification rows (1/7/11/23/27). Payment/Finance rows (15/16) carry the heaviest prior audit lineage and re-audit LAST, riding their FIN-CP02 + P0/P1/P2 remediation trails.

## 6. Closure status

PM-AUD-01 = **AGENT-SIDE COMPLETE** for the trio's audit half. All findings are documentation; zero code/schema/workflow paths changed; HARN-01..08 frozen surfaces untouched; no credentials requested or used; HARN-09 runtime stays **OPEN / owner-blocked** (HARN-10 registry denial — unchanged); the owner decision register (DEC-008/009/010/012/013 + domain policies) still gates every implementation lane. The next batch options: PM1-REM-01 (the remediation batch above) or PM-AUD-02 (License + Delivery) — the owner chooses; both are agent-side executable.

---

## 7. Batch push evidence (the closure record, 2026-12-28 — first-hand)

The PM-AUD-01 batch push at `a8adcd7` (4 commits: plan 8256794 → deliverable 592b62f → master inventory §10 4df016d → ledger rows a8adcd7): **CI run 52312057101 (push) SUCCESS** — the docs-only lane (job 161784856126 detector success; job 161784974009 CI summary success; job 161784976146 PHP matrix skipped by design, the code tree unchanged since `e39cff6`) + **Docs Audit Sync run 52312129576 (workflow_run) SUCCESS**. PK/FK posture: zero migration paths in the batch — the Wave B matrix dispatch 52307914192 @ `8a9f768` stands as the 3/3-green schema evidence (the migration set is unchanged since, proven by diff). This closure-note push's own lanes follow the standing pattern: verified at the next session's continuation recovery.

## 8. Remediation closure record (2026-12-28 — first-hand, PM1-REM-01)

The PM-AUD-01 findings' remediation batch closed at `ff45d93` (six commits: RED cacc342 + RED fix-up 530febb + GREEN fabcdc2 + CI-feedback r1 1bd21ae / r2 c742c4f / r3 ff45d93; plan docs/plans/2026-12-28-pm1-rem-01-creation-lane-remediation.md): the RED state observed first-hand on the runner (run 52317701890 @ 530febb — exactly the six intended failures), the GREEN final **CI 52324942374 (push) SUCCESS** with Tests 2148/9739 + 42 env-skips, Security 260/834, **MysqlConcurrency 42/2433 — CartUpsert C1/C2, OrderPlacement, and CheckoutExpiry X1/X2 green on MySQL 8.4** (X2 driving the real ConfirmCheckout money machine end-to-end), migrations:gate 3× PASSED, composer audit 0, vite ok, + Docs Audit Sync 52326251788 SUCCESS. **PM1-CART-01 / PM1-ORD-01 / PM1-CHK-01 REMEDIATED (the last proven on the real DB by their new lanes); PM1-COV-01 CLOSED** (every money-creation lane now carries real-DB concurrency evidence). Zero migration paths (diff `e39cff6..ff45d93`; the Wave B dispatch 52307914192 stands as the schema evidence); the ledger rows + master inventory §10.1 carry the full record. The audit's module verdicts stand with their concurrency-evidence halves now closed (§1.5's "one bounded code-carrying batch away" is discharged). Next per the recorded sequencing: PM-AUD-02 (License + Delivery, rows 18/19).
