# Batch Plan — PM-AUD-05: Per-Module Deep Audit — Identity + Creator + Promotion + Notification + Admin & Audit (rows 1 / 7 / 11 / 23 / 27)

**Date:** 2026-12-29 · **Author:** agent (Principal Software Architect / Security Auditor / Lead QA Engineer)
**Work order:** the user's "lanjut" — the recorded sequencing's installment after the PM4-REM-01 closure (master inventory §10.7). The plan and the audit were produced in the same session: the work order called the next unit directly (no "prepared while CI runs" step preceded it).
**Baseline:** `5dfb894` (the PM4-REM-01 closure commit; docs-only — the five module trees are code-identical to the GREEN `4872706`).
**Row-label correction:** the PM-AUD-04 documents named the next rows "(Identity, Creator, Notification, Admin, Settings)"; the master inventory's rows are **11 = Promotion**, **23 = Notification**, **27 = Admin & Audit**; **Settings is row 28** and is NOT in this batch. The row numbers are the key.
**Scope:** Identity (37 files), Creator (37), Promotion (28) + its Checkout consumers, Notification (30) + the kernel dispatcher/outbox publisher/scheduler, Admin (19) + the repo-wide privileged-mutation sweep. Tests on the grep basis: Identity 42 (+2 MySQL lanes), Creator 48, Promotion 39 (+24 Checkout-side), Notification 42, Admin 38. The mysql-concurrency suite (22 files) holds no Creator / Promotion / Notification-claim / Admin lane.

## 1. Batch nature

- **READ-ONLY deep audit** of the five module roots: every route → validation → command → policy → repository SQL → migration → test mapping read first-hand; findings become remediation work items (PM5-REM-01/02 if warranted), never in-batch edits.
- **Docs-only paths:** `docs/**` (this plan, one deliverable under `docs/audit/PER-MODULE/`, the master inventory §10.8 append, PROGRESS/SDD_LEDGER/MEMORY rows).
- **The real-engine rule (standing):** every engine- or entry-point-conditional path in scope is EXECUTED on the local user-space MySQL 8.4.10 / through the real `spark` entry, never only read — the `FOR UPDATE` branches (coupon, creator application), the outbox drain, the audit writer under strict mode, the scheduler's command discovery.
- **The mutation probe (standing since PM-AUD-04):** any wiring with no lane is removed locally, the full Tests suite is run against the mutated tree, the result recorded, the files restored and the tree verified clean.
- **PK/FK audit (first-hand from the migration files, cross-checked against the live DDL):** Identity `user_profiles` PK + UNIQUE(user_id) + FK CASCADE · `identity_tokens` PK + UNIQUE(token_hash) + KEY(user_id, purpose) + FK CASCADE · Creator `creator_applications` PK + KEY(user_id) + KEY(status, decided_at) + FK user_id (no UNIQUE on user_id) · `creator_profiles`/`creator_stores`/`creator_payout_profiles` PK + UNIQUE(user_id) (+ UNIQUE(slug) on stores) + FK · Promotion `coupons` PK + UNIQUE(code) · `coupon_redemptions` PK + UNIQUE(order_id) + KEY(coupon_id, buyer_id) + 3 FK RESTRICT · Notification `outbox_events` PK + UNIQUE(event_id) + 2 KEY · `notification_templates` PK + UNIQUE(template_key, version) · `notification_attempts` PK + 2 KEY + FK RESTRICT · Admin `audit_logs` PK + 4 KEY, no FK. Zero migration paths changed.

## 2. Method (REA → superpowers, per module)

Five parallel read-only passes proposed findings with `file:line` evidence; **every cited line was then re-read first-hand** and every probe executed by the auditor. Hypotheses (none a finding until read + executed):

- **Identity:** token-consume atomicity and replay; session invalidation on reset; MFA enrollment/challenge/enforcement (the matrix says "policy-unit level"); enumeration on register/forgot; who grants privilege; rate-limit coverage; PK/FK.
- **Creator:** the application state machine (lock/CAS or guard-then-unconditional), approve × reject, a second application while pending, the group grant's transactional relation to the decision; profile ownership; payout encryption (library, key source, AAD, decrypt sites); the Finance contract; KYC markers.
- **Promotion:** the redemption claim under concurrency (conditional UPDATE vs lock-verify-insert; `used_count` absent), both CI4 shapes, rollback on cancel/refund/expiry, currency match, discount math, snapshot immutability, code entropy, enumeration oracle + rate limits, the admin surface, the Checkout consumers' trust in the evaluation DTO.
- **Notification:** claim/retry/idempotency (the processor + repository), the DLQ/replay contract, template sanitization (render engine, escaping, header injection), the preview sandbox, the event → template map (recipient resolution), the transport binding, the scheduler entry.
- **Admin & Audit:** the repo-wide privileged-mutation sweep (route → permission → audit → transaction), the writer's serialization/truncation/redaction/failure posture, the table's append-only posture, the reads on MySQL, the users monitor + dashboard, secret leakage, test gaps (incl. the absence of a property test).

## 3. Deliverable

`docs/audit/PER-MODULE/PM-AUD-05-IDENTITY-CREATOR-PROMOTION-NOTIFICATION-ADMIN.md` — the series' fifth installment: a cross-cutting section (the scheduler), then per module (a) inventory, (b) verified-positive lanes with file:line evidence, (c) findings with severity + remediation checkpoints, (d) PK/FK posture; a mutation-probe section; cross-module conclusions; the remediation sequencing; closure status. Executed probes quoted verbatim.

## 4. Acceptance criteria

1. Five modules evidence-templated with first-hand file:line evidence; every finding dispositioned with severity and a separate-batch remediation checkpoint; every executed probe's output quoted; the mutation probe's result recorded with its restoration.
2. PK/FK posture recorded per migration (cross-checked against the live DDL); zero migration paths changed.
3. Master inventory §10.8 append-only block; PROGRESS/MEMORY/SDD rows; docs-only CI green; docs-audit-sync green.
4. Zero code/schema/workflow paths committed; HARN-01..08 frozen; no credentials; HARN-09 runtime stays OPEN/owner-blocked; the DEC register untouched — owner notes recorded OPEN, never decided.

## 5. Push plan

Single batch push at completion → poll the docs-only CI lane + docs-audit-sync → the closure-note commit's own lanes follow the standing next-session recovery pattern. No schema-contract dispatch. After PM-AUD-05 the recorded sequencing continues: PM5-REM-01 (if warranted) → rows 15/16 (Payment/Finance) LAST → Settings (28), the remaining PRESENT row without a deep audit.

## 6. Push record (append-only) + deviations from §1-§4, recorded honestly

| Push | Content | Observed locally FIRST | CI |
|---|---|---|---|
| Audit | the deliverable + this plan + master inventory §10.8 + PROGRESS/SDD_LEDGER/MEMORY rows + this record | ten probes executed on the local MySQL 8.4.10 / the real `spark` entry (outputs quoted in the deliverable); the mutation probe: full Tests suite against the mutated tree — GREEN 2224 / 9923 / 56 skipped, identical to the clean baseline; both files restored, `git status` clean | CI 52527678580 SUCCESS (docs-only, PHP job skipped by design) · Docs Audit Sync 52527753826 SUCCESS (ids in the deliverable §9) |
| Closure | the commit carrying the closure record | — | recorded in the next session's recovery note |

Deviations and corrections, first-hand: (1) the plan's hypothesis list did not name the scheduler — the scout's "is the email handler registered when run via `spark tasks`?" open question led to `php spark outbox:process` and the P0; (2) the plan's "PK/FK cross-checked against the live DDL" was executed for all five modules (the live DDL also exposed `users.username varchar(30)` and the absence of `used_count` on `coupons`); (3) the first grant probe draft reported "no log line" — the log file is `writable/logs/log-<date>.log` (not `.php`); corrected: one `[identity] group grant failed` line IS written; (4) the username probe's first run used a bare `INSERT INTO users` (fails on NOT NULL columns) — the fixture moved to Shield's provider; (5) the mutation probe was applied to two wirings in ONE run (a green result under both proves neither is covered — recorded as such); (6) the series' P3/P4 vocabulary was extended with P0/P1/P2 because two findings are release blockers proven by execution. Acceptance criteria 1-4 met: five modules evidence-templated, every probe quoted, the mutation result + restoration recorded, PK/FK recorded against the live DDL, zero code/schema/workflow paths.
