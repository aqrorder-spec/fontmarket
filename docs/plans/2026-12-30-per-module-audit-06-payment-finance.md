# Batch Plan — PM-AUD-06: Per-Module Deep Audit — Payment + Finance (rows 15 / 16 — the FIN-CP02 trails, the series' LAST installment)

**Date:** 2026-12-30 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** the user's "lanjut sesuai pengurutan yang dicatat: audit + remediasi Payment/Finance (baris 15/16, terakhir — jalur FIN-CP02) → Settings (28)" — the recorded sequencing's final per-module installment. The plan and the audit were produced in the same session: the work order named the batch; this plan is the writing-plans record of what was executed.
**Baseline:** `185c96b` (the PM5-REM-02 closure head; tree in sync with origin).
**Scope:** Payment (116 files / 7 migrations / 27 test-path files — 13 application commands, 3 queries, the webhook + sandbox presentation pair, the Fake + PayPal adapter sets, 6 repositories, 5 CLI commands) + Finance (87 files / 4 migrations / 20 test-path files — 7 commands, 3 queries, the two subscribers, 9 repositories, the two presentations, 3 CLI commands) — both READ against their FIN-CP02 trails (docs/audit/FIN-CP02, baseline 649adc5: F01..F14, FIN-INV-01..12, the REC oracle, the scale records).

## 1. Batch nature

- **READ-ONLY deep audit** of the two module roots: every route → validation → command → policy → repository SQL → migration → test mapping read first-hand; findings become remediation work orders for a separate batch (PM6-REM-01, the user's "audit + remediasi" in two batches per the series' §2.2 discipline).
- **Docs-only paths:** `docs/**` (this plan, the deliverable under `docs/audit/PER-MODULE/`, the master inventory §10.11 append, PROGRESS/SDD_LEDGER/MEMORY rows).
- **The real-engine rule (standing), honestly degraded this session:** the sandbox recycled AGAIN — the user-space MySQL binary is gone (sudo locked; mariadb-only in apt). Engine-conditional evidence stays CI-side (the 185c96b closure runs); the local instruments are PHP 8.4.1 + the SQLite Tests harness + the intl polyfill via PHPRC. Every SQLite-executable probe was EXECUTED locally; every MySQL-only claim stays a read + a CI-backed lane count, recorded as such.
- **The mutation probe (standing):** the Finance production wiring (both event subscriptions) removed locally, the full Tests suite run against the mutated tree, the result recorded, the files restored, the tree verified clean.
- **PK/FK audit (first-hand from the migration files):** all 25 FK statements across both modules re-read (targets, RESTRICT posture, nullable-UNIQUE disciplines); the live-DDL cross-check deferred to CI (no engine locally) with the reviewed schema contract at version 5 as the authoritative posture.

## 2. Method (REA → superpowers, per module)

Two parallel read-only passes proposed findings with file:line evidence; every cited line re-read first-hand; six probes executed (five SQLite-capable + the mutation probe).

- **Payment:** the row 15 mandates — provider capability preflight, server-side capture, webhook signature verification, event uniqueness, refund identity/retry/reconciliation, transaction boundary, mock-labelling; the F06-class CLI surfaces (resolve/late-recovery/retry); the settlement protocol's boundary posture; the PayPal adapter's verification-service call.
- **Finance:** the row 16 mandates — double-entry/conservation (the guard re-executed), settlement/refund allocation, retry recovery, payout claim/lease, reconciliation, idempotency anchors; the wiring lane question (the mutation probe); the two presentations' authorization surfaces.
- **The FIN-CP02 trails:** every F01..F14 disposition + the three remediated invariants re-verified at HEAD; the owner-side items (F14/PD-02/03/04, PRODUCTION_GAPS) re-recorded untouched.

## 3. Deliverable

`docs/audit/PER-MODULE/PM-AUD-06-PAYMENT-FINANCE.md` — the series' sixth installment: per module (a) inventory, (b) verified spine, (c) findings with severity + remediation checkpoints, (d) PK/FK posture; then the FIN-CP02 trail table, the mutation probe + cross-module conclusions, the remediation sequencing (PM6-REM-01), and the closure status.

## 4. Acceptance criteria

1. Both modules evidence-templated with first-hand file:line evidence; every finding dispositioned with severity and a separate-batch remediation checkpoint; every executed probe's output quoted; the two local-toolchain artifacts recorded as artifacts (never findings).
2. PK/FK posture recorded per migration; zero migration paths changed.
3. Master inventory §10.11 append-only block; PROGRESS/MEMORY/SDD rows; docs-only CI green; docs-audit-sync green.
4. Zero code/schema/workflow paths committed; HARN-01..08 frozen; no credentials; HARN-09 runtime stays OPEN/owner-blocked; the DEC register untouched — owner notes recorded OPEN, never decided.

## 5. Push plan

Single batch push at completion → poll the docs-only CI lane + docs-audit-sync → the closure-note commit follows. No schema-contract dispatch. The remediation batch (PM6-REM-01) gets its own plan: the two F06-class gates + lanes, the two wiring lanes with the mutation as acceptance, the fixture fix, the catch arm — zero migration paths.
