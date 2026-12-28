# Batch Plan — PM-AUD-01: Per-Module Deep Audit — Cart / Checkout / Order (the money-path pre-payment trio)

**Date:** 2026-12-28 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** the user's "audit permodul lanjutan sebelum implementasi" this session — the per-module deeper-audit continuation BEFORE any P0-domain implementation batch. With the §13.10 wave sequence (A/B/C/D) complete, the standing per-module work items are the master inventory §2 rows whose "full-matrix audit" Wave D delivered only as coverage snapshots: rows 10 (Cart), 13 (Checkout), 14 (Order) — the money-path pre-payment trio — are first.
**Baseline:** `5b13798` (Waves C+D ledger closure). Baseline lanes verified first-hand this session at the batch start: CI **52310071277** SUCCESS (docs-only lane: detector + summary green, PHP matrix skipped by design) + Docs Audit Sync **52310127321** SUCCESS — the Waves C+D final push pair that had not yet been recorded as verified. Code evidence floor: CI 52302164658 @ `e39cff6` (Tests 2135/9707 + 37 skips, Security 260/834, MysqlConcurrency 37/2291, gates 3× PASSED); every push since is docs-only, proven by diff each time.

## 1. Batch nature

- **READ-ONLY deep audit** of the three module roots against their trees at `5b13798`: every route → validation → command → domain invariant → repository SQL → migration → test mapping read first-hand; negative-path matrices re-counted; the mysql-concurrency suite membership re-verified. Zero implementation: findings become remediation work items (a separate code-carrying batch class, TDD RED/GREEN, PK/FK audit on any migration), never in-batch edits.
- **Docs-only paths:** `docs/**` (one plan, one new deliverable under `docs/audit/PER-MODULE/`, the master inventory §10 append, PROGRESS/SDD_LEDGER/MEMORY rows).
- **TDD RED/GREEN: N/A** (no code). Guard surfaces: the docs-audit-sync registries + self-test, ci-summary, EngagementAuditDocsConsistencyTest (no Engagement doc touched — pre-verified).
- **PK/FK audit (the standing mandate):** every trio migration read first-hand and its PK/FK/UNIQUE posture recorded in the deliverable §Migrations per module — read-only verification, zero migration paths changed.

## 2. Method

Per §13.5 discipline at `5b13798`: (1) full recursive read of the three module trees (Cart 31 files / Checkout 37 / Order 48); (2) the route → validation → command → invariant → repository → migration trace per surface; (3) test-matrix verification per module (the Wave D baseline counts re-taken: Cart 51 / Checkout 79 / Order 56 test methods); (4) the mysql-concurrency suite membership mapped to the trio (order expiry×settlement covered by ExpiryConcurrencyTest; cart/checkout placement lanes confirmed absent); (5) scheduler registration verified in `app/Config/Tasks.php` (cart:cleanup daily 03:00; order:expire every 5 min; checkout:expire-sessions every 15 min); (6) PK/FK/UNIQUE posture per migration file.

## 3. Deliverable

`docs/audit/PER-MODULE/PM-AUD-01-CART-CHECKOUT-ORDER.md` — the per-module deep-audit report: per module (a) the inventory table, (b) the verified-positive lanes with file:line evidence, (c) the findings with severity + exposure + remediation checkpoint, (d) the PK/FK posture, (e) the coverage map (tests + concurrency + scheduler). Findings so far (first-hand): PM1-CART-01 (upsert stale-read race, P3), PM1-ORD-01 (placement check-then-insert race, P3), PM1-CHK-01 (coupon writes not state-guarded at SQL level, P4 hardening note), PM1-COV-01 (concurrency-lane evidence gaps, P3).

## 4. Acceptance criteria

1. All three modules evidence-templated with first-hand file:line evidence; every finding dispositioned (finding/hardening-note/verified) with severity and a remediation checkpoint that is a separate code-carrying batch class.
2. PK/FK posture recorded per module from the migration files; zero migration paths changed.
3. Master inventory §10 append-only block; PROGRESS/MEMORY/SDD rows; docs-only CI green; docs-audit-sync green.
4. Zero code/schema/workflow paths; HARN-01..08 frozen; no credentials; HARN-09 runtime stays OPEN/owner-blocked.

## 5. Push plan

Single batch push at completion (per the standing instruction: push when the batch task finishes) → poll the docs-only CI lane + docs-audit-sync → closure statement in the ledger row. No schema-contract dispatch (migration set unchanged since the Wave B dispatch 52307914192, 3/3 green — the standing evidence; re-proven by diff at this batch).
