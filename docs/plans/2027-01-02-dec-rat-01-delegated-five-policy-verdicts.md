# DEC-RAT-01 — the delegated five-row policy ratification (SPEC / PLAN / SDD)

**Source directive (the owner, 2027-01-02, verbatim):** "DEC-020/022/023 (Localization): sumber FX, freshness, kebijakan konversi/pembulatan, locale yang didukung / DEC-026/027 (Tax): yurisdiksi operasional, perlakuan VAT/GST/PPN, withholding — silahkan lanjut implementasi, kamu update sendiri csv nya."

**What the directive is:** an explicit, dated delegation by the owner of five POLICY rows of `docs/audit/PHASE2-SCOPE-DECISION-PACKET.csv` (DEC-020/022/023 for D06 Localization / Multi-Currency; DEC-026/027 for D17 Tax / Compliance) — the owner authorizes the agent to fill `owner_verdict` on those five rows. It supersedes, for exactly those five rows, the standing "36-baris paket milik owner" holdout; the other 31 rows (10 scope + 21 policy) remain owner-side, untouched.

## 0. REA findings that bound this batch (first-hand, this session)

1. **The validator's contract** (`scripts/docs-audit-sync/decision_packet.py`): `status` ∈ {OPEN, RATIFIED}; OPEN + filled verdict = FAIL (an agent never closes a gate unilaterally); RATIFIED requires verdict + date. The delegated ratification is exactly a `status` transition the validator permits when the owner has spoken — here, by directive.
2. **What a policy verdict unblocks** (the packet's own words): "the encoding of that seam **inside the domain's plan**." The domain's plan (WO §5) requires the SCOPE row — not delegated, stays OPEN. So this batch changes ZERO code: there are no code seams for these five DECs today (D06 has no FX code at all; D17's TBD constants hang on DEC-008/DEC-011, both OPEN, both not delegated).
3. **D06's own recorded prerequisite** (discovery §12): "No FX/locale build without **DEC-008 + DEC-IDR-PAYMENT-ROUTE** + DEC-022/023." DEC-008/IDR-PAYMENT-ROUTE stay OPEN → even with 022/023 ratified, no FX build is executable. D06's register `business_policy_status` stays OPEN.
4. **D17's own recorded rule** (discovery §12/§14 + register row): "legal/tax rates and filing obligations **must never be inferred** (WO §4.1; master inventory row 17)"; the DO-NOT-IMPLEMENT list pins `TAX_MINOR_DEFAULT`/`WITHHOLDING_SECONDS` "without an owner decision". The delegated verdict therefore may not invent a rate: the honest delegated value ratifies the EXISTING explicit zero-posture as a decided default (TBD → decided-zero), leaving rate activation to the owner-supplied legally-reviewed policy. All of D17's policy halves (owner_decision_ids) are covered by 026/027 → D17's register `business_policy_status` → **DECIDED** (enum-legal).
5. **D13 — a NEW ledger defect found while ratifying (recorded, never papered over):** the packet's DEC-020 row (domain D06, the FX question) is neither in the PRD's DEC register (where **DEC-020 = Multi-tenant architecture, Post-MVP, OPEN — a DIFFERENT decision, untouched by this batch**) nor proposed by the D06 discovery report (which proposed only DEC-022/023 — "neither exists in the register (PRD ends at DEC-020)"). The packet author created a third D06 row and re-used the colliding id. The collision is recorded in DEC-020's verdict text itself and as hygiene note D13 in the closing records; renumbering (e.g. → DEC-049) is a future owner-side ledger pass.

## 1. SPEC — the five verdict values (agent-drafted safe-defaults; revisable by the owner at any time)

Provenance is recorded INSIDE each verdict cell (there is no signature column): `DELEGATED (owner directive 2027-01-02 …)`.

- **DEC-020** (packet row; duplicates 022/023's question): the FX policy of DEC-022 verbatim + the D13 collision note.
- **DEC-022 (FX source & conversion policy):** source = admin-managed immutable snapshots (operator-entered mid-rate, Bank Indonesia as the documented reference; NO external rate API — zero new credentials, consistent with the standing no-credentials posture); freshness = a snapshot is usable only inside its effective window; checkout locks the freshest snapshot effective at confirm; stale/missing = fail-closed typed refusal, never a silent fallback; conversion = integer minor-unit math end-to-end (Common\Money), applied only at the charge boundary; rounding = half-up to the quote currency's minor unit, once, at that boundary. The build still waits on DEC-008 + DEC-IDR-PAYMENT-ROUTE + SCOPE-D06.
- **DEC-023 (supported locales & formatting):** locales at launch = `id` + `en` (the PRD's two languages); resolution = deterministic negotiate-then-fallback-to-en; per-locale formatting through the existing intl-based helpers; additional locales only by a future verdict.
- **DEC-026 (tax jurisdictions, rates & invoicing):** operating jurisdictions at launch = NONE ACTIVATED — the zero-tax posture becomes a decided default, no longer a TBD marker; no legal rate, nexus, invoice-numbering rule or filing obligation is inferred; any future activation requires the owner-supplied, qualified-tax/legal-reviewed policy (the discovery's standing caveat stays attached); the code TBD markers stay pinned at their decided zero.
- **DEC-027 (creator tax documentation & retention):** not collected at launch (nothing to store or retain); when activated, storage must ride the `encryption.key` posture (SSOT §11 OPS-002) with append-only retention; withholding on payouts stays 0 — that half belongs to DEC-011 (payout policy, OPEN), untouched.

**Non-goals:** the 10 scope rows (no module roots, no WO §5 domain plans, no migrations — the PK/FK posture untouched, contract stays v7); DEC-008/DEC-IDR-PAYMENT-ROUTE/DEC-011/DEC-012 (staying owner-side); any inferred legal rate/jurisdiction/filing rule; any new credential; any code change at all.

## 2. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Write this plan doc (done at this commit) | — |
| 2 | CSV: the five rows → `status=RATIFIED` + verdict texts + `verdict_date=2027-01-02` | `decision_packet.py` local: VALID |
| 3 | Register: D17 `business_policy_status` OPEN→DECIDED + notes for D06/D17 citing the delegated ratification | `domain_register.py` local: VALID |
| 4 | Packet .md: append the ratification log (append-only; the "not a decision" header stays, superseded-for-five-rows by the log below it) | read-back |
| 5 | SDD_LEDGER: §2 register note + a DEC-RAT-01 row; PROGRESS row; MEMORY Lesson 70; inventory §26 block (the delegation act, the five values, D13, the honest boundary, push evidence) | read-back |
| 6 | Commit + push (PAT) | CI + Docs Audit Sync read step-by-step, both green |
| 7 | Agent memory update + close-out | — |

## 3. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| Provenance lives in the verdict cell | `DELEGATED (owner directive 2027-01-02 …)` prefix | no signature column exists; the cell is the only free-text surface — the record must never masquerade as the owner's own hand |
| Tax verdict = decided-zero, never an invented rate | jurisdictions NONE ACTIVATED; TBD markers → decided zero | the repo's own standing rule (never infer legal rates); delegation covers the DECISION, not the ability to invent legal facts |
| FX = admin-managed snapshots, not a live provider API | operator-entered BI-referenced mid-rate | zero new credentials (the standing constraint); fail-closed beats a silent fetch; the owner can swap a provider later |
| D06 register stays OPEN | DEC-008 + DEC-IDR-PAYMENT-ROUTE remain | the discovery's own prerequisite chain; ratifying 022/023 does not decide the currency route |
| D17 register → DECIDED | all its policy halves are the delegated pair | the enum's honest state; scope row (build) still OWNER_DECISION_REQUIRED |
| D13 recorded, not renumbered | collision note inside DEC-020's verdict + hygiene record | renumbering ids is an owner-side ledger pass; silent renumbering would break the packet↔report extraction |
| Zero code this batch | the packet's own unblock text: "encoding of that seam inside the domain's plan" — the plan needs the scope row | no scope delegated ⇒ no seam to encode; the only executable content is the ratification + the records |

## 4. Acceptance criteria

- [x] `decision_packet.py` VALID locally with the five RATIFIED rows; the other 31 rows untouched (10 scope + 21 policy, all OPEN).
- [x] `domain_register.py` VALID with D17 DECIDED / D06 OPEN-with-note; no scope/implementation/evidence column touched.
- [x] D13 recorded in three places (DEC-020's verdict, SDD row, inventory §26); the PRD's DEC-020 (multi-tenant) explicitly recorded as untouched.
- [x] CI + Docs Audit Sync green at the pushed head, read step-by-step — CI green at both heads (53181324194 @ c2da68a, 53181664836 @ 428e543, every step read); the Sync went green at the evidence commit after the two recorded riders (the packet self-test's snapshot lanes resynced; the matrix re-cited after scripts/** made the rider head code-carrying).
- [x] No code/schema/workflow paths; PK/FK posture untouched (contract stays v7, 45 migrations); no credentials; no scope row closed; no legal rate inferred.


## Amendment addendum (2027-01-02, same day — DEC-RAT-01a)

The owner's follow-up directive (verbatim: "tarif pajak kamu karang saja, karena kan belum live produksi") amended DEC-026: the no-inference rule is relaxed for the pre-production horizon — agent-drafted PLACEHOLDER rates authorized for development/staging (labeled non-legal test values), with the replacement gate unchanged (qualified-tax/legal-reviewed owner-supplied rates before any production activation; zero-tax stays the production posture). The amendment touches rates only; the scope rows are untouched. Recorded: the packet CSV (verdict cell + log), the register's D17 note, SDD (DEC-RAT-01a row), inventory §26 amendment, PROGRESS, MEMORY Lesson 74, this addendum.
