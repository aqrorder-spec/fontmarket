# Phase 2 Scope & Policy Decision Packet (WO Phase 2 — the ratification surface)

**Repository:** `aqrorder-spec/fontmarket` · **Batch:** PHASE2-DEC-PACKET (2027-01-01) · **Status of Phase 2: NOT STARTED — gated exactly here.**

This is the ONE surface the owner fills to unblock Phase 2 of the work order ("create implementation plans for missing domains", §5). The work order's own gate order: **no domain implementation may start while its scope is `OWNER_DECISION_REQUIRED` and its business policies are `OPEN`** — and all ten no-root domains are exactly that (`docs/audit/28-DOMAIN-IMPLEMENTATION-REGISTER.csv`). Nothing here is decided; every row is a question with a blank verdict.

**How to ratify:** for each row in [PHASE2-SCOPE-DECISION-PACKET.csv](PHASE2-SCOPE-DECISION-PACKET.csv), write your verdict in `owner_verdict` (for scope rows: `MVP_REQUIRED`, `POST_MVP`, or `OUT_OF_SCOPE_APPROVED`; for policy rows: your own answer), the date, and your initials. A scope row marked `MVP_REQUIRED` unblocks (as its own next batch) the domain's WO §5 implementation plan — plan, migration review (the PK/FK posture audit), frozen seams, lanes. A policy verdict unblocks the encoding of that seam inside the domain's plan. Rows left OPEN stay OPEN — never silently defaulted.

## The count reconciliation (recorded first-hand)

- **26 proposed DEC ids live in the ten discovery reports: `DEC-020..027` + `DEC-031..048`** (ids 028–030 were never assigned — a gap, not a missing row). This is the mechanical extraction, each id traced to its report.
- The user's Phase 2 line says **25**; the inventory's Phase 1 note once said **28**. Neither is the first-hand number: 25 under-counts by one; 28 counted the family including references the reports make to existing ids. The packet carries the 26 with their sources; the discrepancy is recorded, never papered over.

## The ten scope decisions

| # | Domain (register id) | Scope question in one line | Proposed DEC ids it carries | Existing DEC deps |
|---|---|---|---|---|
| 1 | D05 Content / Blog | SSOT-mandated editorial domain vs the PRD's silence — build, defer, or drop? | DEC-021 | DEC-019; the unnumbered editorial register |
| 2 | D06 Localization / Multi-Currency | Locale/FX domain vs money primitives — build, defer, or drop? | DEC-020, DEC-022, DEC-023 | DEC-008; DEC-IDR-PAYMENT-ROUTE |
| 3 | D09 Services Marketplace | Gigs/escrow/briefs domain — build, defer, or drop? | DEC-024 | DEC-010/011/012 |
| 4 | D12 Marketing | Attribution/affiliate domain (never the coupon core) — build, defer, or drop? | DEC-025 | DEC-010/011 |
| 5 | D17 Tax / Compliance | Jurisdiction/tax/invoice domain — build, defer, or drop? | DEC-026, DEC-027 | DEC-008; DEC-014 |
| 6 | D20 Support / Dispute | Case-management domain beyond order dispute vocabulary — build, defer, or drop? | DEC-031, DEC-032, DEC-033, DEC-034 | DEC-012; DEC-001 |
| 7 | D21 Integration Hub | General connector/registry domain — build, defer, or drop? | DEC-035, DEC-036, DEC-037, DEC-038 | DEC-006 |
| 8 | D22 Developer / Public API | Versioned public API domain — build, defer, or drop? | DEC-039, DEC-040, DEC-041 | DEC-006/007 |
| 9 | D24 Automation | Workflow/rule engine domain — build, defer, or drop? | DEC-042, DEC-043, DEC-044, DEC-045 | the consent themes (inventory §5) |
| 10 | D26 Operations | Operator console/observability domain — build, defer, or drop? | DEC-046, DEC-047, DEC-048 | PV-10 |

Every question's full text, the options, and the blank verdict columns live in the CSV. The per-domain discovery reports (the `source` column) carry the evidence, the proposed aggregates/state machines, and each report's DO-NOT-IMPLEMENT list — read those for the substance behind each question.

## What this packet is NOT

- It is not a decision: 36 rows, all `status=OPEN`, all `owner_verdict` blank — enforced mechanically by the Docs Audit Sync validator (`scripts/docs-audit-sync/decision_packet.py`), which fails if the agent (or anyone) pre-fills a verdict, drops one of the 26 ids, or invents a row.
- It is not a scope commitment: the register's ten rows stay `OWNER_DECISION_REQUIRED` until the corresponding verdict lands here with a date.
- It carries no code, no schema, no credentials: zero migration paths (PK/FK posture untouched); the only executable artifact is the validator itself (which rides the code commit of this batch, per MEMORY Lesson 53).

## Related registers

The full owner-side open set (96 items at the WO Phase 7 close) lives in [OWNER-PENDING-VERIFICATION-REGISTER.csv](OWNER-PENDING-VERIFICATION-REGISTER.csv) — production verification, integration drills, release gates; this packet covers the Phase 2 subset only (the ten scope decisions + the 26 policy proposals). The standing DEC register (DEC-001..019 + DEC-IDR-PAYMENT-ROUTE, with DEC-006 closed) is `docs/SDD_LEDGER.md` §2, which now also records the 26 as PROPOSED.

## Ratification log (append-only)

- **2027-01-02 — five policy rows RATIFIED-BY-DELEGATION** (the owner's directive, verbatim: "silahkan lanjut implementasi, kamu update sendiri csv nya"): DEC-020, DEC-022, DEC-023 (D06 Localization / Multi-Currency) + DEC-026, DEC-027 (D17 Tax / Compliance) — `status=RATIFIED`, `verdict_date=2027-01-02`, provenance recorded inside each verdict cell. The verdict values are agent-drafted safe-defaults, revisable by the owner at any time: FX = admin-managed BI-referenced snapshots (fail-closed staleness, minor-unit half-up rounding at the charge boundary); locales = id + en; tax = jurisdictions NONE ACTIVATED (the zero-tax posture becomes decided, **no legal rate inferred** — the qualified tax/legal review caveat stays attached to any activation); creator tax docs = not collected at launch (encryption posture binding when activated). **The header above ("36 rows, all OPEN") is superseded for exactly these five rows by this log.** What this does NOT unblock: the 31 remaining rows (10 scope + 21 policy) stay OPEN; no domain implementation plan, no module root, no migration (the PK/FK posture untouched); the FX build still waits on DEC-008 + DEC-IDR-PAYMENT-ROUTE (both OPEN); withholding stays with DEC-011 (OPEN).
- **D13 — ledger hygiene found while ratifying (recorded, never papered over):** the packet's DEC-020 row re-uses an id that the PRD's DEC register already assigns to **Multi-tenant architecture** (Post-MVP, OPEN — untouched by the delegation); the D06 discovery report proposed only DEC-022/023. The collision is recorded in DEC-020's own verdict cell; renumbering (e.g. → DEC-049) belongs to a future owner-side ledger pass.
- **2027-01-02 (amendment) — DEC-026 relaxed for the pre-production horizon** (the owner's follow-up directive, verbatim: "tarif pajak kamu karang saja, karena kan belum live produksi"): agent-drafted PLACEHOLDER rates are authorized for development/staging — non-legal test values, labeled as placeholders wherever they land — with the standing replacement gate unchanged: qualified-tax/legal-reviewed, owner-supplied rates before any production activation (the zero-tax posture stays the production posture until then). The amendment touches rates only; the scope rows are untouched by it.
- **2027-01-02 — SCOPE-D06 RATIFIED-BY-DIALOG (MVP_REQUIRED):** the owner's dialog answer unblocks the Localization / Multi-Currency domain's WO §5 implementation plan — executed as batch D06-BUILD-01 (`docs/plans/2027-01-02-d06-localization-mvp-build.md`). When the domain gains its module root, this packet's SCOPE-D06 row exits (the validator's coverage contract: scope rows cover exactly the register's still-no-root domains) — THIS LOG ENTRY preserves the RATIFIED record.
- **2027-01-02 — DEC-008's default-currency half DECIDED (ADR-0043, ledger-recorded):** the owner's accompanying directive, verbatim: "default currency saat ini fokus ke USD, IDR akan di bangun saat semua sudah tahap produksi" — default currency = **USD now; IDR activation deferred to the production horizon**. DEC-IDR-PAYMENT-ROUTE stays OPEN, dormant with the deferral. (The supported SET stays IDR+USD per ADR-0024 — only the default/activation posture is decided here.) The remaining nine scope rows and 21 policy rows stay OPEN — SCOPE-D17 among them (the owner's answer to the Tax scope question addressed currency, not the Tax classification — the row stays honestly OPEN until the owner classifies it).
- **2027-01-02 (closure) — SCOPE-D06 exits the packet (35 rows now):** the D06 domain gained its module root (`modules/Localization`, D06-BUILD-01 CLOSED @ `45858e0`) — its register row left the no-root set, so the packet's scope rows cover the nine still-open domains exactly per the validator's coverage contract. THIS LOG preserves the RATIFIED record: **SCOPE-D06 = MVP_REQUIRED (OWNER SCOPE VERDICT, dialog 2027-01-02)** — the decision that unblocked the domain's WO §5 build. The nine remaining scope rows stay OPEN.
- **2027-01-02 (closure) — SCOPE-D17 exits the packet (34 rows now):** the Tax/Compliance domain gained its module root (`modules/Tax`, D17-BUILD-01 CLOSED @ `49994a9`) — its register row left the no-root set, so the packet's scope rows cover the eight still-open domains exactly per the validator's coverage contract. THIS LOG preserves the RATIFIED record: **SCOPE-D17 = MVP_REQUIRED (OWNER SCOPE VERDICT, dialog 2027-01-02, verbatim "lanjutkan ke tax mvp")** — with the owner-supplied rate (11%) carried into DEC-026's amended verdict. The eight remaining scope rows stay OPEN.
