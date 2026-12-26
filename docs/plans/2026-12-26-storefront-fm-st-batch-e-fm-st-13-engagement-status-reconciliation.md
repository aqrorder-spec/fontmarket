# STOREFRONT Batch E — FM-ST-13 engagement-status ledger/matrix reconciliation

> Remediation plan for the last open agent-side storefront re-audit finding
> (§FM-ST-13, P2 — audit traceability / release governance). Pipeline:
> this plan → TDD guard lane + the reconciliation fix → CI feedback →
> closure ledger (STOREFRONT-AUDIT.md + PROGRESS/MEMORY/SDD_LEDGER).
> Baseline `e816018` / CI runs 51952739457 + 51952739463 (both `success`).

## 1. The finding (re-verified first-hand at baseline e816018)

**Re-audit §FM-ST-13 (P2):** "Engagement status is inconsistent across source
and audit documents." ADR-0026 is ACCEPTED and explicitly activates reviews
and wishlists; the implementation, routes, migrations, and feature tests
exist; yet the audit books still record the module as an inert placeholder.
Impact: the release/audit dashboard understates implemented functionality and
omits current acceptance evidence — incorrect checkpoint decisions and
duplicate work.

**First-hand re-verification at HEAD `e816018` (this session, full re-run —
the claims below were re-checked in source, not assumed):**

- **Code reality (the side the books contradict):**
  `modules/Engagement/` = 57 PHP files — 3 controllers (Review /
  Wishlist / AdminReviewModeration), 10 commands, 4 queries, 3 migrations
  (`2026-12-23-100000` reviews; `-100100` wishlists + wishlist_items;
  `-100200` review_reports), 5 views; 15 routes in
  `Config/Routes.php` (public reviews + public collections; buyer
  submit/update/delete/report; wishlist create/add/remove/visibility; admin
  moderation + report resolution; the STOREFRONT FM-ST-07
  `POST /wishlists/items` detail-form entry). Module README declares
  **ACTIVE — activated by the owner's post-MVP scope decision (2026-12-23)
  per ADR-0026**. ADR-0026 is ACCEPTED (`docs/ADR/README.md` row 26).
  Matrix §2.18 already reads "Engagement — **CI-VERIFIED (ADR-0026
  activation)**" with activation evidence run `51122232125` @ `c6959ad`
  (2026-12-22) plus the four fix-loop runs (`51112298970`, `51115051019`,
  `51118893412`, `51120923750`). Tests: 4 feature classes / 25 lanes
  (ReviewSubmitOwn 6, WishlistFlow 8, AdminReviewModeration 7,
  ReviewsPublicPage 4) + unit/integration suites — green in every current
  CI run (latest `51952739457` @ `e816018`: Tests 1887/8566).

- **The seven stale surfaces (each located by line this session):**
  1. `docs/audit/MODULE-FLOW-ACCEPTANCE.csv` row 80 — the single
     Engagement row: "N/A - POST-MVP … future activation per module README …
     **no code exists BY DESIGN**"; test_path points at the module README;
     responsibility "owner (scope)".
  2. `docs/audit/flow/FLOW-TEST-MATRIX.csv` rows 45–46 — "N/A (post-MVP
     inert placeholder — docs/audit/README.md disposition)", empty Test-file
     column, owner (scope).
  3. `docs/audit/README.md` — §"Engagement (implementation audit status:
     MISSING) — formal disposition" still presents the inert state as
     standing (and cites a module README "declaring INERT" that no longer
     declares it); the audit-result vocabulary line: "1 × N/A — POST-MVP
     (Engagement)".
  4. `docs/SDD_LEDGER.md` — §1 decision log carries **no ADR-0026 row at
     all** (the log jumps ADR-0024 → ADR-0027); §4 risk register still
     presents "Engagement: post-MVP inert placeholder — formal disposition
     recorded 2026-12-22" as the live risk posture.
  5. `docs/MEMORY.md` line ~378 — the lesson "Post-MVP placeholders are
     N/A, not MISSING: Engagement's zero-code state is the DESIGNED PRD
     §4.2 scope gate" states the pre-activation state as current.
  6. `docs/audit/MODULE-COMPLETION-MATRIX.md` — the 18-module summary
     table's Engagement row is still "N/A — POST-MVP" across all six
     dimensions + "Designed inert placeholder" while **the same document's
     §2.18 says CI-VERIFIED** — the matrix contradicts itself; the counts
     line reads "CI-VERIFIED = 17; N/A — POST-MVP = 1".
  7. `docs/PROGRESS.md` — the 2026-12-22 activation batch
     (`72b55cf` → fix-loop commits → `c6959ad`, green `51122232125`)
     wrote **no push row and no memory entry** — the root cause of the
     whole drift: the activation never reached the ledger.

## 2. Spec invariant

Every audit surface that asserts an implementation status must match the
code reality at HEAD: **the Engagement module is ACTIVATED (ADR-0026) and
CI-VERIFIED.** No surface may present it as an inert / N-A post-MVP
placeholder with no code; superseded dispositions carry an explicit
**SUPERSEDED → ADR-0026** marker (history preserved, never rewritten — the
house supersession discipline). The reconciliation must not overstate in the
other direction either: "follow" / social feeds stay **out of scope by
ADR-0026 design** (§1 "Nothing else"); the matrix §2.18 owner actions
(first live moderation, the `engagement.reviews.moderate` grant,
production-MySQL behavior verification) stay **MANUAL-REQUIRED**; green CI
never implies production-verified.

## 3. Design (per surface)

### 3.1 `MODULE-FLOW-ACCEPTANCE.csv` — row 80 → 8 live flow rows

One row per real flow, every column populated with the real route/command/
lane names, evidence tier `VERIFIED-CI`, `ci_run` = the current-HEAD green
run (`51952739457` @ `e816018`; refreshed to this batch's own green run in
the closure commit — the session-19 convention), responsibility `agent`:

1. Review submit (verified-purchase gate; pending + invisible; audited) —
   `ReviewSubmitOwnTest` + unit `SubmitReviewTest`.
2. Own-review edit + soft delete (pending window; evidence preserved) —
   `ReviewSubmitOwnTest` + unit `OwnReviewCommandsTest`.
3. Review report (one per review/reporter; never auto-suspends) — unit
   `OwnReviewCommandsTest` (report lanes).
4. Moderation + report resolution (approve/reject/suspend/reinstate with
   reason; report dismiss/confirm) — `AdminReviewModerationTest` + unit
   `ReviewEntityTest`/`ReviewStatusTest`.
5. Public review listing + computed rating summary (non-approved never
   render; unknown product 404) — `ReviewsPublicPageTest`.
6. Wishlist item ops (create private-default; add published-only; unique
   pair; idempotent remove; foreign list refused) — `WishlistFlowTest` +
   unit `WishlistCommandsTest`.
7. Public collection view (visibility switch; private 404 for strangers;
   guest reads public) — `WishlistFlowTest`.
8. Product-detail save-to-wishlist (STOREFRONT FM-ST-07 entry: ids-only
   form → the UNCHANGED AddItemToWishlist command; IDOR/draft/duplicate
   refused) — `ProductDetailWishlistTest`.

### 3.2 `FLOW-TEST-MATRIX.csv` — rows 45–46 → 3 rows

Two live rows (wishlist lifecycle incl. public collection; review lifecycle
incl. moderation) with real test files, `VERIFIED-CI`, `agent`, and one
explicit honesty row: "Social follow — N/A (**outside ADR-0026 scope by
design** — ADR-0026 §1 excludes social feeds; no follow feature exists or
is planned)". This preserves the old row's "follow" mention with the correct
vocabulary instead of silently dropping it.

### 3.3 `docs/audit/README.md`

The formal-disposition section heading gains `[SUPERSEDED 2026-12-23 by
ADR-0026]`; a superseding paragraph (activation + the live status pointer to
matrix §2.18) precedes the preserved original text. The audit-result line
("17 × CI-VERIFIED and 1 × N/A — POST-MVP (Engagement)") gains a bracketed
2026-12-26 reconciliation annotation (18 × CI-VERIFIED; the historical
session quotes stay verbatim).

### 3.4 `docs/audit/MODULE-COMPLETION-MATRIX.md`

The summary-table Engagement row becomes the §2.18-consistent row: Code/
Business flow/Tests `VERIFIED-CI (ADR-0026 activation)`; Provider `N/A — no
outbound provider surface`; Credentials `N/A`; Prod-readiness
`MANUAL-REQUIRED`; Overall **CI-VERIFIED (ADR-0026)**; blocker cell: owner
first-live-moderation + permission grant + production-MySQL verification.
Counts line 17 → 18 with the ADR-0026 note; a current-status "ADR-0026
activation reconciliation (2026-12-26)" note joins the header notes; the
discrepancy-register item 4 ("Engagement row MISSING → re-vocabularied …
nothing new was implemented") is annotated superseded-by-activation.
Historical session blockquotes are never rewritten.

### 3.5 `docs/SDD_LEDGER.md`

§1 decision log gains the missing **ADR-0026 row** (ACCEPTED; the activation
decision summary: reviews verified-purchase eligibility via the additive
`findActiveForProduct` seam, pre-moderation state machine, unique
buyer/product, reports never auto-suspending, private-default wishlists with
public switch + unique pairs, computed non-materialized summary; evidence
run `51122232125` @ `c6959ad`; matrix §2.18 pointer). §4 risk-register
Engagement cell is marked **SUPERSEDED by ADR-0026 (2026-12-23)** — the
scope-creep risk is now "exercised by the owner's explicit scope
instruction"; its open half (follow/social feeds + newsletter) stays
post-MVP. §5 change-log entry lands with the closure commit.

### 3.6 `docs/MEMORY.md`

The line-~378 lesson is annotated SUPERSEDED-in-part (the Engagement
application is superseded by ADR-0026; the vocabulary discipline itself
stays valid for future post-MVP modules). The Batch E entry + the drift
root-cause lesson (an activation batch that writes no ledger rows drifts
every book that cites the old state — hence the guard lane) land with the
closure commit.

### 3.7 `docs/PROGRESS.md`

A **retroactive activation row** dated 2026-12-22 (commits `72b55cf` →
`2b2739c` → `f751508` → `c6959ad`; green `51122232125`; explicit marker:
"ledger row recorded 2026-12-26 in STOREFRONT Batch E — the activation
batch predates FM-ST-13 and wrote no ledger rows; recorded now per the
FM-ST-13 acceptance 'memory/progress' reconciliation"). The Batch E row
lands with the closure commit.

### 3.8 `tests/architecture/EngagementAuditDocsConsistencyTest.php` — the guard lane

New file under `tests/architecture/` (the `Tests\Architecture` meta-test
convention of `MigrationInventoryTest` / `NoRawDbCalls…Test`), reading
repo files through `ROOTPATH`. Four lanes (§4 below). Purpose: the
FM-ST-13 class of drift (books citing a superseded module state) can never
silently return.

## 4. TDD lanes (invariant assertions, no timing, no line numbers)

1. `testModuleFlowAcceptanceCsvMatchesActivatedEngagementReality` — parse
   with `fgetcsv`; ≥7 Engagement rows carry evidence tier `VERIFIED-CI`;
   every cited `tests/…` path exists on disk; NO Engagement row contains the
   stale vocabulary (`inert placeholder`, `no code exists`, `POST-MVP`);
   no Engagement row's flow field contains `follow` (scope honesty — the
   follow row lives only in FLOW-TEST-MATRIX with the out-of-scope reason).
2. `testFlowTestMatrixCsvMatchesActivatedEngagementReality` — ≥2 Engagement
   rows with a non-empty Test-file column whose files exist on disk and
   `VERIFIED-CI` in the CI run/status; NO Engagement row contains `inert
   placeholder`; a row without a test file (the follow row) must carry the
   explicit outside-ADR-0026-scope reason.
3. `testSupersededDispositionsAreMarked` — the audit README's Engagement
   disposition heading carries `SUPERSEDED` + `ADR-0026`; MEMORY's
   post-MVP-placeholder lesson carries the SUPERSEDED/ADR-0026 marker;
   SDD_LEDGER's §4 risk-register Engagement cell references ADR-0026;
   `modules/Engagement/README.md` still anchors ACTIVE + ADR-0026.
4. `testModuleCompletionMatrixMatchesActivation` — the summary-table
   Engagement row contains `CI-VERIFIED` and `ADR-0026`, its Overall cell is
   not `N/A — POST-MVP`; the counts line reflects `CI-VERIFIED = 18`.

TDD order: the lane file is authored against the STALE state (red by
design), the reconciliation turns it green; both land in ONE fix commit
because local PHP is unavailable this session — CI is the sole executor
(the standing constraint since the HARNESS batches; the red state is
recorded here in the plan instead of a local failing run).

## 5. Boundaries

- Zero application/production code; zero migration/schema paths — **PK/FK
  property audit N/A** (no `*/Database/Migrations/**` touched; the three
  Engagement migrations' PK/unique/FK floors were already audited and gated
  at activation — CI-GATE-001's EXPECTED_TABLES 64→68; the manifest is
  unchanged and the gate stays PASSED).
- History preserved: superseded markers annotate, historical session
  blockquotes stay verbatim, no row's original text is silently rewritten.
- No overstatement: follow/social feeds stay honestly out-of-scope;
  Engagement remains a post-MVP PRD section ACTIVATED by an owner scope
  decision (never reclassified as an MVP module); owner gates unchanged
  (FM-ST-05/06/08/12/14, the HARNESS local evidence pack, FIN-CP02 items).
- The SDD decision-log rows for ADR-0025/0029…0037 are a separately-noted
  ledger-maintenance backlog — observed and recorded in the closure, NOT
  this batch's scope (this batch adds only the in-scope ADR-0026 row).
- Storefront checkpoint REMAINS HOLD after Batch E (the gate closes only on
  the owner-side evidence: FM-ST-12 deliverability, MFA/session-revocation/
  newsletter decisions, k6 staging, browser/VLM pass).

## 6. Risks

- **Guard-lane fragility** → all four lanes assert vocabulary invariants and
  file existence, never line numbers or full-row equality.
- **CSV quoting discipline** (the session-14 lesson) → the new rows are
  hand-authored with exact quoting; the guard lane itself re-parses both
  CSVs with `fgetcsv`, so a malformed row fails the suite (the re-parse
  guard rides the lane).
- **CI-feedback risk** → asserted markers use the exact strings shipped in
  this batch; any divergence surfaces as a red lane with a readable
  message, fixed in a follow-up commit per the house feedback loop.
