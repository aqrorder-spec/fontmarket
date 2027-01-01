# MOM-08 — full dual-mode regression + performance (SPEC / PLAN / SDD)

**Source:** the continuing MOM series ("lanjut" after MOM-07 closed at `8d7ef2c`). The owner SSOT §13 FINAL step: **MOM-08 — "Run both modes, MySQL 8.4, MariaDB, security tests, query/performance checks, and evidence review. List production-only gaps separately."** With this batch the SSOT's TDD sequence is COMPLETE agent-side.

**Entry state (first-hand, post second sandbox recycle):** `main` HEAD `8d7ef2c` (CI 53147345794 + sync 53147371272 success — verified step-by-step). Toolchain rebuilt (clone + static PHP 8.4.23 + composer); the calibration reproduced identically (full suite 2859/11729, exactly the two known deltas — Lesson 60's discipline applied before any work).

## 0. SPEC (from the SSOT's own mandates)

1. **Dual-mode regression (both modes pass):** ONE lane drives the REAL transition machine through the full cycle — MULTI→SINGLE (executor, §8.3 preflight satisfied by staging an active commission rule) and back SINGLE→MULTI — asserting in SINGLE: the seller capabilities fail closed (resolver + guard + navigation), the SHARED refund capability stays enabled, the historical configuration rows stay readable/immutable (v1 untouched), and the maker-checker/transition invariants held; and after the return: every seller surface green again. Zero direct mode-string writes — the machine is the only path (already proven T-12; the regression keeps it).
2. **Query/performance checks (§10 performance section, agent-side measurable):** the resolver's batch contract — resolving ALL 7 registry keys costs EXACTLY the same bounded query count as resolving ONE (no per-capability queries; the SSOT's "Resolve a page's capability set in a batch"), and the warm (cached) resolution costs ZERO SQL (the MOM-07 seam). Cold ≤ 2 SQL (one settings row + one overrides read — the repository's own shape). The concurrent-reads-during-publication half is real-engine territory: CI's MysqlConcurrency suite + the §10.2-cited runs are the recorded evidence.
3. **MySQL 8.4 / MariaDB / security tests (the engine/lanes that need real engines):** the standing CI evidence — the Schema Contract Matrix on BOTH engines (MySQL 8.4 + MariaDB 11.4 parity, post gate 79 tables/105 FK/147 unique/history 51=51), the MysqlConcurrency suite (66/2738 green at the batch head), and the Security suite (278/881 green at the batch head) — cited first-hand as the evidence-review, never re-claimed as local execution.
4. **Evidence review (§15 acceptance criteria walk):** the inventory §23 block walks the SSOT's own §15 checklist rows and records which lane/prose proves each; the rows needing owner/live action are listed as gaps, never claimed.
5. **Production-only gaps — LISTED SEPARATELY (§13's own mandate):** the live MySQL/MariaDB production verification, live-provider credential items (already recorded PRODUCTION_VERIFICATION_REQUIRED by the §8.3 preflights), dashboards/alerting (owner infra), the cross-instance cache propagation (owner's Redis backend swap + the outbox consumer), the MOM HTTP/admin surface (the standing D28 gap), staging/live-site gates (the packet rows + PV register) — each with its owner-side register pointer.

### Non-goals (recorded, not silently dropped)

- No new production machinery: this batch is REGRESSION + MEASUREMENT + REVIEW. The only code is the two lanes.
- No owner gate closed (the packet's 36 rows, the PV register untouched; D28's PARTIAL closure verdict belongs to the owner).

## 1. PLAN

| # | Step | Verification |
|---|---|---|
| 1 | `ModeTransitionDualModeRegressionTest` — the full machine cycle (both modes) with the §8.3 prerequisite staged; assertions on the fail-closed/shared/historical surfaces in SINGLE and the restored state after the return | integration lanes |
| 2 | `MarketplaceResolverPerformanceTest` — the batch-query contract (1 key vs 7 keys: EQUAL query counts) + warm = 0 SQL (cache enabled, DBQuery counted) | performance lanes |
| 3 | Full local suite (the two calibrated deltas only) + push + CI/Smoke/Docs-sync verified first-hand | every step green |
| 4 | Docs: inventory §23 (the §15 walk + the production-only gap list), SDD ledger ADR-0042 + change log, register D28 note (MOM-01..08 COMPLETE agent-side), PROGRESS, MEMORY lesson; agent memory | validators green |

## 2. SDD ledger for this batch

| Decision | Value | Why |
|---|---|---|
| The regression drives the REAL machine (not fixture modes) | both transitions through the executor | "both modes pass" means the TRANSITIONED state, not a staged string |
| §8.3 prerequisite staged by the lane | an active commission rule + the single→multi preflight needs it | the lane's focus is the dual-mode SEMANTICS; the rule staging is fixture, not product |
| Performance = DBQuery-count assertions | the §10 metrics measurable deterministically in-process | latency walls are engine/infra-dependent — recorded as gaps, never faked |
| Engine/security evidence = CI citations read first-hand | the suites need real engines | honest boundary: the agent-side lane is SQLite by design (MEMORY session-10/11 note) |
| Zero migrations | regression + measurement only | PK/FK posture unchanged |

## 3. Acceptance criteria

- [ ] The dual-mode regression lane green: SINGLE disables every seller surface (resolver/guard/navigation) while the shared refund surface and the historical rows hold; MULTI restored after the return.
- [ ] The performance lanes green: 1-key vs 7-key resolutions cost EQUAL bounded queries (cold ≤2, warm 0 SQL).
- [ ] Full local suite green (only the two calibrated toolchain deltas); CI + Smoke + Docs Audit Sync green at the batch head, read first-hand.
- [ ] The inventory §23 block: the §15 acceptance-criteria walk + the production-only gap list; the register's D28 row records MOM-01..08 COMPLETE agent-side (the HTTP/admin gap + owner gates unchanged).
- [ ] Zero migrations; the packet's 36 rows and every owner register untouched.
