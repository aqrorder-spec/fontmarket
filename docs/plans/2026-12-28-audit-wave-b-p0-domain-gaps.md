# Batch Plan — AUDIT Wave B: P0 Shared-Domain Gap Discovery (the pre-implementation audit)

**Date:** 2026-12-28 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** HARN-11-RESIDUAL-REMEDIATION-H11-T06.md §13.10 "Wave B — P0 shared domain and money-path gaps" (the recommended execution sequence of the §13 repository-wide re-audit). The Wave A closure (345dc5e) gated Wave B behind "per-domain discovery+plan" and the user's go; the go was received this session ("update memory dan run wave B").
**Baseline:** `a34d23a` (DOCS-AUDIT-SYNC Phase 1 agent-side closure; origin/main in sync). Baseline CI pair verified first-hand this session: CI **52304275169** SUCCESS + Docs Audit Sync **52304340436** SUCCESS — the zero-assumption re-verification the prior session could not complete. Code-carrying evidence floor: the full-suite pair at `e39cff6` (CI 52302164658) on a byte-identical code tree (a34d23a = e39cff6 + 5 docs files, `git diff --name-only e39cff6 a34d23a` proven).

## 1. Scope — exactly the §13.10 Wave B lanes

1. Localization / FX snapshot and default-currency boundary.
2. Tax / Compliance snapshot and ledger liability contract.
3. Services Marketplace escrow, milestone, IP/license and dispute contracts.
4. Support / Dispute state machine and financial freeze behavior.
5. Marketing commission attribution/refund reversal contract.
6. Operating Mode registry/resolver/enforcement and transition preflight (the MOM-00 read-only discovery — the required-first checkpoint).
7. Re-run financial consistency and schema-contract checks without production credentials.

## 2. Batch nature (what this batch IS and IS NOT)

- **READ-ONLY discovery + audit documentation + per-domain remediation planning.** Zero implementation: every §13.10 Wave B lane is owner-decision-gated (DEC-008/010/011/012/013/014, DEC-IDR-PAYMENT-ROUTE, plus the per-domain policy decisions); the audit mandate never converts a code default into an owner decision and never invents domain policy.
- **Docs-only paths** (`docs/**` only): the ci.yml docs-only lane applies (cheap detector; expensive engineering suites SKIPPED by design — the DOCS-AUDIT-SYNC cost contract). The genuine re-run of the schema-contract matrix is by explicit `workflow_dispatch` at the batch HEAD — the FIN-CP02 §5.3 precedent.
- **TDD RED/GREEN: N/A** (no code is authored). The guard surfaces that must stay green through the push: `EngagementAuditDocsConsistencyTest`, the docs-audit-sync registries + self-test step, the always-on ci-summary context. New audit documents map automatically via the documentation-map catch-all globs (`docs/audit/**` → ACTIVE_AUDIT_DOCUMENT; `docs/plans/**` → ACTIVE_PLAN) — zero registry edits required.
- **PK/FK audit:** zero migration paths in the batch → no PK/FK property changes to author; the standing rule is satisfied by re-verifying the existing contract posture unchanged (§5).

## 3. Method — per-domain, the §13.5 read-only discovery discipline

For each of the six domains, executed at `a34d23a` first-hand (ripgrep-backed sweeps over `modules/`, `app/`, `app/Common/`, routes, migrations, jobs, events, tests; keyword + vocabulary + content-level passes; false positives resolved to the exact substring that matched):

1. Re-probe the domain keyword set (the Wave A sweeps deepened to content level).
2. Map the cross-cutting primitives that partially serve the domain (Money/SupportedCurrencies, currency columns, commission engine, dispute vocabulary, Settings surface).
3. Record every finding in the §13.10 per-module evidence template (verbatim fields).
4. Classify: `NO MODULE ROOT FOUND — CONFIRMED` / `PARTIAL CROSS-CUTTING PRIMITIVES` + the exact reuse boundary.
5. Split the remediation plan into agent-side next actions vs owner-side required decisions.
6. Correct any Wave A phrasing that the deeper sweep shows to be a matching artifact (append-only, with the correction named).

## 4. Evidence template (§13.10 verbatim, one row per domain)

```text
Module:
Target responsibility:
Repository root / cross-cutting path:
Routes and controllers:
Application commands / queries:
Domain entities / policies / invariants:
Repositories / adapters:
Migrations / tables / FK / unique / indexes:
Tests (unit / integration / feature / concurrency / security):
CI workflow + run ID + commit SHA:
Agent-side findings:
Owner-side decisions:
Production-only gaps:
Risk / severity:
Next remediation checkpoint:
Acceptance criteria:
Final status:
```

## 5. Financial consistency + schema-contract re-run plan (the §13.10 line 7)

- **Financial consistency surfaces (in-repository, no credentials):** `tests/mysql-concurrency/` — `FinancialScaleMeasurementTest`, `PayoutConcurrencyTest`, `SettlementConcurrencyTest`, `RefundAllocationConcurrencyTest`, `RefundConcurrencyTest`, `RefundInitialLeaseConcurrencyTest` (+ expiry/identity lanes) and the Finance conservation lanes inside the Tests suite (double-entry settlement, refund adjustment, platform-funded coupon leg). Evidence basis: MysqlConcurrency **37/2291** + Tests **2135/9707** + migrations:gate 3× PASSED at `e39cff6` (CI 52302164658) on the byte-identical code tree; the batch adds docs only, so the suite conclusions transfer by code identity (the diff is proven, not assumed).
- **Schema-contract surfaces:** `scripts/database/schema-contract.json` (contract_version 4 @ `0a0435c`): 41 migration files / 75 expected tables / 64 module-owned tables / 626 columns / **64 PK assertions / 61 UNIQUE / 98 FK** / 54 required indexes / `known_gaps: []`; `MigrationsGateCommand` coded floors (EXPECTED_TABLES 75, MIN_FOREIGN_KEYS 72, MIN_UNIQUE_INDEXES 40). Last path-triggered matrix run 52169951607 @ `2d9ae3ad` SUCCESS with the migration set byte-identical to HEAD (`git diff --name-only 2d9ae3ad..HEAD -- '*Migrations*' 'app/Commands/MigrationsGateCommand.php'` = 0 paths).
- **The genuine re-run:** dispatch `schema-contract-matrix.yml` at the Wave B batch HEAD after the push → poll the three jobs (MySQL 8.4 / MariaDB 11.4 / parity) to completion → record run ID + conclusions in the evidence-closure commit. No production credentials; disposable CI databases only.

## 6. Skill applicability (the standing meta-instruction, stated for the record)

- **REA (reverse-engineering mapping):** executed — the discovery sweeps ARE the mapping; results recorded per-domain.
- **Superpowers pipeline:** this plan is the spec+plan; the SDD ledger decision row files at closure; RED/GREEN N/A per §2.
- **ripgrep:** used for every sweep (agent tooling is ripgrep-backed; patterns recorded verbatim in the discovery doc).
- **scale+measurement test:** the financial scale/measurement surface is `FinancialScaleMeasurementTest` inside the MysqlConcurrency CI job — evidence carried at the code-identical tree (52302164658); no new scale test is possible in a docs-only batch (local PHP unavailable; CI is the sole executor — recorded, not silently skipped).
- **vlm / frontend-design / compare-vs-reference-image:** N/A — zero UI surface in this batch; the visual audit stays deferred behind the owner booting the app and supplying reference images (MEMORY session 1).
- **context7 / webfetch:** N/A — every Wave B evidence source is repository-internal; no external framework/provider claim is made or needed (guardrail: no invented external facts).

## 7. Acceptance criteria

1. All six §13.10 Wave B domains have a completed evidence-template row with first-hand discovery evidence (patterns, hit lists, false positives resolved).
2. Every `NO MODULE ROOT FOUND` Wave A status is either CONFIRMED (with the deepened evidence) or corrected append-only with the artifact named.
3. The financial consistency + schema-contract re-run lane is executed or honestly recorded (dispatch run ID + conclusions; code-identity argument proven by diff).
4. The master inventory gains an append-only Wave B block; PROGRESS/MEMORY/SDD rows filed; the docs-only CI lane green on the push; docs-audit-sync completes; the schema-contract dispatch completes 3/3 success.
5. Zero code/schema/workflow paths changed; PK/FK posture re-verified unchanged; no credentials requested or used; HARN-01..08 frozen; HARN-09 runtime stays OPEN (owner-blocked).

## 8. Ledger + push plan

Single batch push at completion (commits: memory update → this plan → the discovery deliverable → the master-inventory Wave B block → PROGRESS/SDD rows) → poll the docs-only CI lane + docs-audit-sync → dispatch schema-contract-matrix at the pushed HEAD → poll → evidence-closure commit (dispatch + sync run IDs) → final push + poll → closure statement in the reply. Push happens at batch boundaries only, per the standing push discipline.
