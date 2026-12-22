# Agent Operating Rules — FontMarket

## Non-negotiable rules

1. **Scope lock:** work only on the active requirement/checkpoint named by the owner. No opportunistic redesign or feature creep.
2. **Source hierarchy:** approved PO decision log → PRD v2.2 → accepted ADR → checkpoint/plan → code → agent assumption.
3. **TBD protection:** no invented payment provider, currency, commission, fee, tax, refund, revocation, KYC, payout, guest-checkout or license policy.
4. **Boundaries:** controllers validate/coordinate only; application layer owns use cases and authorization; domain owns invariants/state transitions; infrastructure owns SQL/adapters; views are side-effect free.
5. **Module isolation:** never read/write another module's tables or models directly. Use declared application contracts/events.
6. **Security first:** deny by default; check permission at use-case boundary; re-check object ownership; UI flags are not authorization.
7. **Transaction integrity:** money/state mutations must be transactional; outbox append shares transaction; external side effects happen post-commit and are idempotent.
8. **Tests:** every behavior change adds regression tests, including negative/abuse cases. No test deletion or weakening to make CI green.
9. **Migration safety:** six-digit HHMMSS naming; forward-only unless rollback explicitly supported; validate inventory and clean-DB migration chain.
10. **No secrets:** never add credentials, real webhook payload secrets, private URLs, presigned URLs, buyer PII or tokens to source, logs, fixtures or reports.
11. **No false claims:** distinguish authored, local, CI, staging, production evidence.
12. **Small batches:** one checkpoint / coherent change set per branch/PR; no broad refactors mixed with feature work.

## Before editing

- Fetch latest `main`; record SHA.
- Check working tree is clean; do not overwrite user changes.
- Read all relevant ADRs, requirement IDs, current implementation, tests and migration.
- Write a short implementation plan and threat/impact notes.
- Identify test commands and rollback plan before touching schema or money flows.

## After editing

- Run targeted tests first, then full relevant suite, architecture/security gates, migrations, build.
- Inspect `git diff --check`, `git diff --stat`, full diff and `git status`.
- Update PRD only for approved requirement changes; update ADR for architectural decisions; update TRACEABILITY/CHECKPOINTS/PROGRESS/runbook as appropriate.
- If CI fails, diagnose root cause; do not delete historical evidence or rerun old failed SHA as a substitute for fixing current head.
- Push only with explicit user instruction and verified write access. Prefer branch + PR; never force-push main.
