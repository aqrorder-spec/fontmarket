# MOM-05/06 — the mode-transition state machine (SPEC / PLAN / SDD)

**Source:** the continuing MOM series ("lanjut" after MOM-04 closed at `270dda7`). The owner SSOT §13: **MOM-05 — Single→Multi** ("preflight, impact report, approval, idempotency, lock, publication, outbox, postconditions") and **MOM-06 — Multi→Single** ("seller/financial blockers, ownership disposition, reconciliation, safe recovery") — one batch because both directions share the §8.1 state machine, the §8.2 workflow and the MOM-02 `marketplace_mode_transitions` table. Acceptance rows answered: T-01..T-12, A-08 (unauthorized mode request denied and audited), A-09 (maker-checker), A-11 (idempotency key), A-15's family (history unchanged). MOM-07 (cache/events propagation, A-12/A-13) and MOM-08 (full dual-mode regression) remain their own batches.

**Entry state (first-hand, post-sandbox-rebuild):** `main` HEAD `270dda7` (the MOM-04 close); toolchain rebuilt (static PHP 8.4.23 + SQLite 3.45.2 — the same instrument profile: the two calibrated deltas reproduce exactly, full suite 2833/11647). The MOM spine (ADR-0038) + navigation (ADR-0039) live; the `marketplace_mode_transitions` TABLE exists (MOM-02) with every column this batch needs — zero migrations this batch.

## 0. SPEC (from the SSOT's own mandates)

1. **§8.1 state machine:** `DRAFT→PREFLIGHT→AWAITING_APPROVAL→APPROVED→EXECUTING→COMPLETED`, `PREFLIGHT→BLOCKED`, `EXECUTING→FAILED`; `CANCELLED` before execution; terminal states immutable (correction = a NEW transition record). Enforced through the repo's `TransitionGuard` + an explicit MAP.
2. **§8.2 workflow, agent-side surface:** Request (permission `marketplace.mode.request`) runs the preflight and persists the record + immutable preflight snapshot + impact summary + audit + `TransitionRequested` outbox event → `AWAITING_APPROVAL` (or `BLOCKED` with the explicit report — §8.4: never satisfy blockers by deleting rows/zeroing balances). Approve (permission `marketplace.mode.approve`, a DIFFERENT actor — A-09 maker-checker) → audit + `TransitionApproved`. Execute (re-runs the critical checks — stale preflight detection; CAS on the expected active version; ONE AtomicTransaction: the new immutable version row + the mode + active-pointer swap; `MarketplaceOperatingModeChanged` outbox event + audit) → postcondition verification (re-read: version + mode) → `COMPLETED` / `FAILED` with `failure_code`. Cancel before execution.
3. **§8.3 Single→Multi preflight (credentialless scope):** real checks over real surfaces — schema/module health for the seller machinery (creator tables present), the capability registry's seller keys + dependency graph valid, an ACTIVE commission rule (a missing one is a REAL prerequisite blocker — T-01), payout/ledger/refund-allocation tables present, the permission matrix's creator group non-empty — plus the payment/bank/cloud provider items recorded as `PRODUCTION_VERIFICATION_REQUIRED`, NEVER marked passed on mocks (§8.3's own rule; T-03: the production gap stays open without blocking).
4. **§8.4 Multi→Single blockers — real queries over real tables:** active sellers (creator_stores rows); pending applications (submitted/under_review); pending product submissions (submitted/under_review/changes_requested); seller-owned non-terminal products; unsettled creator ledger nets (per creator account, credit−debit ≠ 0); payouts in flight (requested/approved); open commission accruals (an active commission rule = live revenue-share obligations); orders requiring seller allocation (paid/partially_refunded/disputed) + open refund recovery cases. ANY non-zero → `BLOCKED` with every blocker named in the report.
5. **§8.5 idempotency/concurrency/recovery:** caller-supplied-or-generated idempotency key; a duplicate key returns the EXISTING transition (no second record, no side effects — A-11); ONE open non-terminal transition per scope (a second request → typed refusal); the executor CAS-locks the expected active version; re-invoking an EXECUTING transition (executor crash, T-10) = postcondition check first, then the atomic idempotent re-execution — no duplicate financial effects; a COMPLETED transition is never reversed by a mode-string flip (T-12 — the publisher keeps refusing direct mode changes; reversal requires a NEW transition record).

### Non-goals (recorded, not silently dropped)

- MOM-07 (version-aware cache keys, consumer idempotency A-12/A-13, drift metrics) and MOM-08 (full dual-mode regression + performance lanes) — their own batches.
- No HTTP/admin UI for transitions (the D28-recorded "MOM admin/HTTP surface" gap stays); no CLI command (the executor is a wired use case; the worker/CLI surface joins the same later batch).
- Ownership disposition policy (what happens to seller-owned products on multi→single) is an OWNER decision — the preflight BLOCKS on it, never invents a disposition.

## 1. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | Permissions: `MARKETPLACE_MODE_REQUEST`/`MARKETPLACE_MODE_APPROVE` constants (the admin `'*'` wildcard already grants them — no matrix edit; other groups deliberately do NOT hold them) | unit lane |
| 2 | Domain: ModeTransition entity + ModeTransitionStatus enum/MAP + TransitionPreflight VO (blockers/warnings/production-required + snapshot codec) + exceptions + repository & preflight contracts + 3 outbox events | unit lanes |
| 3 | Infrastructure: DatabaseModeTransitionRepository + DatabaseModeTransitionPreflight (the 8 blocker queries + the §8.3 checks) | integration lanes |
| 4 | Application: Request/Approve/Cancel/Execute use cases + Services wiring | the T-lanes below |
| 5 | Lanes: T-01 blocked-missing-prerequisites; T-02 pass→approval→execution; T-03 production items recorded-not-passed; T-04..T-07 each blocker family isolated; T-08 all-clear→SINGLE; T-09 concurrent; T-10 crash recovery; T-11 postcondition failure; T-12 no-mode-string-flip; A-08 unauthorized denied+audited; A-09 maker-checker; A-11 idempotency; no-op/cancel lanes | integration, real migrated schema |
| 6 | Full local suite (the two calibrated deltas only) + push + CI/Smoke/Docs-sync verified first-hand | every step green |
| 7 | Docs: inventory §21, SDD ledger ADR-0040 + change log, register D28 note, PROGRESS, MEMORY lessons; agent memory | validators green |

## 2. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| Zero migrations | the MOM-02 table carries every column (§6.2) | the state machine is process logic; PK/FK posture unchanged |
| Two permission constants, no matrix edit | admin = `'*'` wildcard (ActorContext::can honors it) | the SSOT names `marketplace.mode.request`; other groups deliberately excluded; owner reshuffles later if wanted |
| BLOCKED = persisted terminal state, not an exception | §8.2 step 5 "present blockers" | the report IS the deliverable; correction = a new transition record |
| Executor is the ONLY mode-change publication path | the publisher's mode-change rejection stays | T-12: no mode-string flip outside the machine |
| Production credential items recorded `PRODUCTION_VERIFICATION_REQUIRED` | §8.3's own credentialless-audit rule | never marked passed on mocks (T-03) |
| Recovery = postcondition-check-then-atomic-reexecute | the publication is one AtomicTransaction | T-10 without a lease column: the atomic boundary IS the lease |
| Fixture postures stage modes directly in lanes | the transition under test is the real path | same approach as the MOM-03 lanes |
| Maker-checker = different USER ids | A-09's own wording ("same actor requests and approves") | both may be admins (the wildcard group) |

## 3. Acceptance criteria

- [ ] The T-01..T-12 + A-08/A-09/A-11 lanes green on the real migrated SQLite schema; every blocker family provable in isolation.
- [ ] A completed SINGLE→MULTI/MULTI→SINGLE transition leaves: a new immutable version row, the swapped pointer+mode, the three outbox events, audit rows at every step — and the publisher still refuses direct mode changes (T-12).
- [ ] Full local suite green (only the two calibrated toolchain deltas); CI + Schema Contract Matrix (if paths) + Smoke + Docs Audit Sync green at the batch head, read first-hand.
- [ ] Zero migrations; the packet's 36 rows untouched; the owner disposition decisions stay OPEN.
