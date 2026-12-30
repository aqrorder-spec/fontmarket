# Ledger Sweep — the still-open agent-side items after the per-module series and PM-RIDER-01 (2026-12-30, HEAD `d7c0898`)

**Work order:** "lanjut" → the recommended unit (a): a READ-ONLY sweep of the ledgers for agent-side items still OPEN, as the measured basis for any batch 2 — never an assumed one. **Zero code, schema, or workflow paths.** Every headline below was re-read first-hand at this HEAD; the extraction was done by three parallel read-only passes over the seven deliverables + the inventory's §10.3–10.16 + the rider plan, and each AGENT-side candidate's code claim was then verified in the tree (the "At HEAD" column). Owner-side registers are listed once, compactly, and **nothing here decides them** (DEC register items never invented; owner notes recorded OPEN).

## 1. Headline

- **No P0, P1 or P2 agent-side finding remains open anywhere in the seven deliverables.** One P3 evidence-gap family stays PARTIALLY CLOSED (PM3-COV-01 b/d, PM4-COV-01 f/c) and one P3 is split agent-capable/owner (PM5-NOT-04, §4). Everything else agent-side is **P4 hardening** or **ledger hygiene**.
- **The largest un-remediated class is cross-cutting, not Catalog's:** 42 files across 8 modules still commit with a bare `transBegin()`/`transCommit()` and never read `transStatus()` — Catalog 22, Engagement 10, Asset 2, Checkout 2, License 2, Payment 2, Identity 1, Order 1; `AtomicTransaction::run` appears in none of Catalog's (PM3-CAT-08 recorded "23 write commands, Catalog 0/23"; the class was never in PM-RIDER-01, which carried only Creator's CRE-03 three). One architecture lane turns the whole class observable; the conversions are the CRE-03 recipe.
- **The ledger disagrees with itself in eleven places** (§5) — none is a code defect; all are append-only records that later records superseded without saying so. They are agent-side hygiene.
- PM-RIDER-01's "batch 1/N" has a measurable N: **one zero-schema, zero-decision batch (§3, recommended) + one schema-carrying item + three "your call" items.**

## 2. Agent-side candidates (verified at HEAD)

| # | ID (sev) | Recorded status (where) | At HEAD (first-hand, `d7c0898`) | Proposed disposition |
|---|---|---|---|---|
| A1 | **PM3-CAT-08 (P4) — the bare-commit class, platform-wide** | "OPEN — hardening for the next code-carrying batch" (inventory §10.5 `:243`, `:253`); never in a rider | 42 files with `transBegin()` and no `transStatus()` under `modules/*/Application`: Catalog 22, Engagement 10, Asset 2, Checkout 2, License 2, Payment 2, Identity 1, Order 1 | **PM-RIDER-02 core:** ONE architecture lane (`NoBareTransactionTest` — no `transBegin()` under `modules/*/Application`), RED at 42 → convert every file to `AtomicTransaction::run` (the CRE-03 recipe), one failure-injection boundary lane per module (the PM5-REM-02 Task 5 recipe + the Lesson-14 teardown rule) |
| A2 | **PM4-ENG-04 + PM3-SRC-02 (P4) — the failure-mask family** | ENG-04 "the failure masks … stays P4/open" (PM-AUD-04 `:183`); SRC-02 closure covers `index` only (inventory `:238` vs PM-AUD-03 `:83`) | `ReviewController::index` `:64` → `:67` renders HTTP 200 on `Throwable`; `AdminReviewModerationController::index` `:80` → `:83` renders "Loading…" at 200; `SearchController::suggest` catches `InvalidSearchTerm` only (`:139`) → a DB failure is a framework 500 | **PM-RIDER-02:** 503/404 mapping + HTTP lanes (the PM3-SRC-02 `index` recipe, once) |
| A3 | **PM3-CAT-03 (P4)** | no disposition anywhere (PM-AUD-03 `:48`; inventory `:225`) | `SuspendProduct`, `ResolveSuspension`, `ArchiveProduct` emit 0 outbox events (audit only) | **PM-RIDER-02:** emit the events + lanes (the DEC-018 indexed-engine motive stays owner-side) |
| A4 | **PM3-CAT-04 / 06 / 07 (P4)** | no disposition anywhere (`:49`–`:52`; inventory `:225`) | not re-read line-by-line here (the audit's readings stand: `max_length` over TEXT, ignored sort keys, no LIMIT on the cards list, type drift) | **PM-RIDER-02:** the mechanical hardening + the lanes that pin it |
| A5 | **PM3-COV-01 (b)/(d) (P3, evidence gap)** | "PARTIALLY CLOSED … Carried forward: (b) the creator/admin HTTP-mapping lanes" (inventory `:241`); the parity lane promised at PM-AUD-03 `:39` | no `CreatorProductsRoutesTest` / `AdminModerationRoutesTest`; `TaxonomyAdminAuthzTest`, `CollectionsAuthzTest`, `CreatorProductIdorTest`, `ModerationWorkflowTest` exist under other names; `AdminMutationGateTest` (PM5-REM-02) now covers every admin POST for guest/buyer | **PM-RIDER-02:** the creator read-route 403/404 mapping lanes + the `ProductPricingQuery` fake-vs-real parity lane; record the admin half as covered by the gate |
| A6 | **PM4-COV-01 (f)/(c) (P3, evidence gap)** | "PARTIALLY CLOSED … the §6.12 gate itself is still a `str_contains` source scan" (PM-AUD-04 `:167`); the rider corrected the docblock only (`:184`) | the gate is `str_contains($source, $needle)` over `file_get_contents` (`MinimumEventCoverageTest` `:54`, `:104-:108`); race lanes exist for the reviews anchor only; 0 of the 10 outbox-derived events has a row-level test | **PM-RIDER-02:** race lanes for `wishlist_items UNIQUE(wishlist_id, product_id)` and `review_reports UNIQUE(review_id, reporter_id)` (the `ReviewSubmitRaceMySqlTest` instrument) + per-event row tests; the runtime gate stays a recorded upgrade, not a decision |
| A7 | **PM5-CRE-04(a) (P4)** | "bounded-recorded" — OUT of the rider by work-order scope, not by a decision (rider plan `:33`); the inventory files it owner-side (`:354`) — the disagreement is §5 D3 | `CreatorPayoutProfileRepository::save` insert `:67` / update `:69` after a select — the select-then-upsert race | **PM-RIDER-02:** classify the UNIQUE-surface collision on both CI4 shapes (the CRE-01 recipe) + a two-connection lane |
| A8 | **PM5-NOT-04, tooling half (P3, mixed)** | filed owner-side as a family (PM-AUD-05 `:283`); the checkpoint is tooling (`:40`) | `attempts` is not incremented in the claim; no replay command | **"Your call" (§4)** — agent-buildable (`outbox:replay <event_id>` with permission + audit; attempts-in-claim); the retention half is owner-side |
| A9 | PM5 §2.4 silent P4s | absent from every OPEN enumeration (`:84` body) | `AuditLogException` has 0 references outside its file (dead); Identity HTTP/rate-limit lanes beyond login absent | **PM-RIDER-02:** delete the dead class (the PM7-SET-03 recipe); the Identity HTTP + rate-limit lanes; the worker-mode actor-staleness evidence lane |
| A10 | PM3-CAT-05 (P4) | no disposition anywhere | **the reorder half is ALREADY FIXED** by PM5-REM-02 Task 10(c) (`AdminTaxonomyController` fetches only when `canManage`) — never recorded against this ID | **Ledger hygiene:** cross-reference; `CATALOG_PRODUCTS_VIEW_OWN` (enforce vs drop the claim) is owner-side |
| A11 | the carried teardown item (inventory `:243`) | "mysql teardown does not clear `analytics_events`" | `analytics_events` IS in the cleanup list (`MysqlConcurrencyTestCase` `:331-:333`) | **Ledger hygiene:** closed, unrecorded |
| S1 | **PM5 §2.4 `identity_tokens UNIQUE(user_id, purpose)` (P4)** | "a schema path, excluded by the batch's constraint" (PM-AUD-05 `:279`) | `addUniqueKey('token_hash')` + a NON-unique `addKey(['user_id','purpose'])` | **The one schema-carrying agent-side item** — a schema batch with the Schema Contract Matrix (the CRE-01 recipe) |

## 3. Recommended batch 2 — PM-RIDER-02 (recommended, not approved; zero owner decisions, zero schema)

1. **A1 the bare-commit class** — the architecture gate first (RED at 42, the honest number), then the conversions module by module with one boundary lane per module. This is the batch's spine: one lane makes the platform's oldest P4 class impossible to re-introduce.
2. **A2 the failure-mask family** — four controllers, one recipe, HTTP lanes.
3. **A3 + A4 Catalog P4s** and **A5 + A6 the two COV-01 residuals** — lanes and small hardening.
4. **A7 + A9** — the payout race classification, the dead class, the Identity lanes.
5. **§5 ledger hygiene** — docs-only, rides the closure.

Carried separately: **S1** (schema, Matrix). **Not in the batch without the user's nod (§4).**

## 4. "Your call" — filed owner-side, agent-capable by recorded precedent

| Item | Why it reads owner-side | Why an agent could do it |
|---|---|---|
| PM5-NOT-04 tooling half (A8) | the family is "the owner-note family" (retention IS owner-side) | the replay command + attempts-in-claim need no policy (PM-AUD-05 `:40`) |
| PM4-ENG-04 wishlist 24-item view + per-owner caps + POST rate policy (PM-AUD-04 `:169` "P4/open" vs `:183` "(owner)") | no DEC/PRD cite anywhere | the same `ratelimit` class was agent-side at PM5-PRO-04(b) |
| PM4-ANA-03 policy halves — key-only scrub, allowlist, `SAMPLE_RATE` enforcement | "POLICY halves" (PM-AUD-04 `:181`) | scrub/allowlist are hardening if the owner declines the policy |
| PM5 §2.4 forgot-password token invalidation + per-IP limit (PM-AUD-05 `:279`) | "(policy)" | the rate-limit precedent again; token invalidation is the same shape as FM-ST-06 (owner) |

## 5. Ledger hygiene — the records disagree with themselves (append-only; none is a code defect)

| # | Disagreement | Correction shape |
|---|---|---|
| D1 | PM3-CAT-08's count "23 / 0 of 23" vs 22 Catalog files today; the class spans 8 modules / 42 files | record the platform-wide number; the gate is the source of truth from now |
| D2 | PM3-CAT-05's reorder half fixed by PM5-REM-02 Task 10(c), unrecorded; the `analytics_events` teardown item closed, unrecorded | cross-reference both |
| D3 | PM5-CRE-04(a): the rider plan says OUT by scope (`:33`), the inventory says owner-side (`:354`) | scope ≠ decision — refile as agent-side (A7) |
| D4 | PM5-NOT-04: PM-AUD-05 `:203` names retention only as the owner note; `:283` + the inventory sweep the tooling into the owner family | split the finding (A8) |
| D5 | PM4-COV-01 "PARTIALLY CLOSED" (`:167`) never superseded; inventory `:356` says the agent side is CLOSED | carry (f)/(c) explicitly (A6) |
| D6 | PM7-SET-01: inventory §10.13 "six P4" (PROVEN) vs PM-AUD-07 `:63/:69/:110/:122` WITHDRAWN "five P4"; commit `181a245` and MEMORY carry six | append-only note: five |
| D7 | PM6 plan: commit `5daf6be` claims "every task step's checkbox ticked" and a push record with deviations; `docs/plans/2026-12-30-pm6-rem-01-*.md` has neither (51 lines, no checkbox, no push record) | append the push record + deviations to the plan |
| D8 | Register omissions: ADR-0014 install-gate owner verification (PM-AUD-07 `:32`, `:53`) and DEC-001 siteName TBD (`:40`) absent from every later owner list | add to the consolidated register list |
| D9 | Sequencing lines stale: inventory `:329` + MEMORY `:1526` still name carried riders as remaining; no "next" line after §10.13 | superseded by §10.16 — record it |
| D10 | PM3-SRC-02 closure covers `index` only; `suggest` + the 200 error states never closed (A2) | carry explicitly |
| D11 | Row-label drift in inventory §10.16 (`:347` "Notification (row 11)", `:350` "rows 12/13 area", `:352` "Admin (row 23)") vs the corrected labels (11 = Promotion, 23 = Notification, 27 = Admin & Audit); PM4-ENG-04 policy split; PM5-ADM-01 six vs seven; severity drift PM5-PRO-03 (P2) under "the P4s" | one errata note |
| D12 | PM-AUD-03 has no closure section (its PM3-REM-01 closure lives only in inventory §10.5); the "Shield session fixture does not exist" blocker (PM-AUD-03 `:39`, plan `:43`) was contradicted by PM-AUD-04 `:47` / PM-AUD-05 `:109` | append a closure cross-reference |

## 6. The owner-side register, compact (recorded OPEN — never decided here)

DEC-001 siteName default · DEC-006 payment providers default · DEC-008 / 009 / 010 / 011 / 012 / 013 / 014 · DEC-018 (search engine) / DEC-019 (preview policy) · DEC-IDR-PAYMENT-ROUTE · ADR-0014 install-gate verification · ADR-0027 deployment posture · AUTH-006 / IDN-03 (MFA provider + login seam) · FM-ST-06 (session invalidation) · F14 / PD-02 / PD-03 / PD-04 · PRODUCTION_GAPS · MOM-01..08 · PM7-SET-05 (vendor-table unique index) · PM2-DEL-02 attempt-limit tolerance · PM3-SRC-03 a–d · PM4-ANA-02 §6.12 reading · PM4-ANA-04 (consent gate, pseudonymous rows) · PM4-ENG-04 owner notes (ADR-0026 §6, soft-deleted slot, queue order) · PM4-ENG-03 queue order · PM5-CRE-01 re-application policy · PM5-PRO-03 a/b/e (ADR-0019) · §1.6(f) consent gate / List-Unsubscribe · §2.4 `identity_tokens` retention · §3.4 zero-consumer contracts + KYC · §5.7 audit IP+UA, `actor_id` dangling, values-never-inspected · `auth_groups_users` UNIQUE (vendor table — the PM7-SET-05 class) · the template-recipient intent · HARN-09 runtime (owner-blocked) · PV-01..PV-11 · inventory §2 owner columns (rows 2, 3, 10, 13, 14, 18, 19).

## 7. Verdict

The agent side of the per-module series is **closed at P0–P2**; what remains is one P3 evidence-gap family, one P3 split, a platform-wide P4 transaction class with a one-lane gate available, a failure-mask family, Catalog's never-dispositioned P4s, and twelve ledger disagreements. **PM-RIDER-02 as composed in §3 is measurable (42 → 0 under the gate; 4 controllers; 2 + 2 COV lanes), zero-decision and zero-schema** — the schema item S1 and the §4 items wait for the user. Plan: to be written on the next "lanjut"; nothing here is executed.
