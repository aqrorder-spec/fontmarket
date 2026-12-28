# Batch Plan — PM-AUD-02: Per-Module Deep Audit — License + Delivery (the post-paid fulfillment pair)

**Date:** 2026-12-28 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** the user's "lanjut" this session — the recorded remediation sequencing's next installment (PM-AUD-01 §5.2: "then the per-module audit series continues: PM-AUD-02 = License + Delivery, the §2 rows 18/19 whose full-matrix audits remain").
**Baseline:** `bacba97` (PM1-REM-01 batch push closure record). Batch-start continuation recovery: the closure-note push's own lanes verified first-hand at the previous session's close (CI 52328245743 + Docs Audit Sync 52328325062, both SUCCESS). Code evidence floor: CI 52324942374 @ `ff45d93` (Tests 2148/9739 + 42 env-skips, Security 260/834, MysqlConcurrency 42/2433, migrations:gate 3× PASSED) — the PM1-REM-01 remediated tree; every push since is docs-only, proven by diff.

## 1. Batch nature

- **READ-ONLY deep audit** of the two module roots against their trees at `bacba97` (License 43 files / Delivery 37 — the fulfillment pair: order.paid → entitlements → download grants): every route → validation → application command → domain invariant → repository SQL → migration → test mapping read first-hand; the negative-path matrices re-counted (Wave D baseline: License 79 / Delivery 49); the mysql-concurrency suite membership re-verified (12 files — NONE License/Delivery). Findings become remediation work items (the separate code-carrying batch class per the standing mandate), never in-batch edits.
- **Docs-only paths:** `docs/**` (one plan, one deliverable under `docs/audit/PER-MODULE/`, the master inventory §10.2 append, PROGRESS/SDD_LEDGER/MEMORY rows).
- **PK/FK audit (the standing mandate):** every migration of the pair read first-hand (0140 templates / 0900 snapshots+entitlements / 1000 delivery / 1225 data-only redaction) with the posture recorded in the deliverable — read-only verification, zero migration paths changed.

## 2. Method

(1) full recursive read of both trees; (2) the route → validation → command → invariant → repository → migration trace per surface; (3) test-matrix re-count per module; (4) the concurrency-suite membership mapped (this is where the real gap lives — the PM-AUD-01 lesson); (5) scheduler registrations verified in `app/Config/Tasks.php`; (6) the outbox-claim discipline read (the issuance race surface: claim-with-lease protects event-vs-event, NOT event-vs-manual-retry); (7) PK/FK posture per migration file.

## 3. Deliverable

`docs/audit/PER-MODULE/PM-AUD-02-LICENSE-DELIVERY.md` — the second installment of the per-module deep-audit series: per module (a) the inventory table, (b) the verified-positive lanes with file:line evidence, (c) the findings with severity + remediation checkpoints, (d) the PK/FK posture, (e) the coverage map. Candidate findings (first-hand): PM2-LIC-01 (issuance per-item check-then-insert + whole-batch rollback on the racing duplicate — the PM1-ORD-01 class on the fulfillment lane), PM2-LIC-02 (entitlement status change guard-then-unconditional-write — the PM1-CHK-01 class), PM2-LIC-03 (template CRUD check-then-insert on name/slug UNIQUEs — admin surface), PM2-DEL-01 (expiry sweep records the event without the conditional-write verdict), PM2-DEL-02 (NO Delivery concurrency lane: the redeem CAS, lazy expiry, and attempt-limit count-then-grant all unproven on the real DB).

## 4. Acceptance criteria

1. Both modules evidence-templated with first-hand file:line evidence; every finding dispositioned with severity and a separate-batch remediation checkpoint.
2. PK/FK posture recorded per migration from the migration files; zero migration paths changed.
3. Master inventory §10.2 append-only block; PROGRESS/MEMORY/SDD rows; docs-only CI green; docs-audit-sync green.
4. Zero code/schema/workflow paths; HARN-01..08 frozen; no credentials; HARN-09 runtime stays OPEN/owner-blocked.

## 5. Push plan

Single batch push at completion (per the standing instruction: push when the batch task finishes) → poll the docs-only CI lane + docs-audit-sync → the closure-note commit's own lanes follow the standing next-session recovery pattern. No schema-contract dispatch (migration set unchanged since the Wave B dispatch 52307914192 — the standing evidence, re-proven by diff).
