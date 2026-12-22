# FontMarket Flow Audit Package

## What this is
A repository-aligned business-flow and CRUD audit blueprint for the 18 modules currently present in `modules/`. It includes system flow, module flowcharts, storefront activity, pagination contract, operation matrix, and a scenario-level test matrix.

## Files
- `docs/MASTER-BUSINESS-FLOWS.md` — Mermaid flowcharts and cross-module behavior.
- `docs/MODULE-CRUD-AUDIT-MATRIX.csv` — resource-level CRUD/read/write/permission/invariant checklist.
- `docs/FLOW-TEST-MATRIX.csv` — CI/staging test scenarios and acceptance criteria.

## Important evidence boundary
This is a **baseline audit specification**, not a claim that every listed feature is implemented or tested. Each matrix row starts `NOT YET AUDITED IN THIS MATRIX`; fill in exact source paths, test paths, CI run and evidence status after inspecting the relevant implementation. PRD v2.2 is marked Draft; unresolved business decisions remain TBD. Do not invent subscription billing, commission, currency, payout, refund, tax, or license rules.

## How to use
1. Read `docs/PRD-v2.2.md`, `docs/TRACEABILITY.md`, `docs/permission-matrix.md`, `docs/ARCHITECTURE.md`, and `docs/SDD_LEDGER.md`.
2. For every matrix row, map exact route/controller -> application command/query -> domain policy -> repository/model -> migration/table -> test.
3. Mark each operation as `VERIFIED-CI`, `TEST-PRESENT`, `CODE-ONLY`, `MANUAL-REQUIRED`, `MISSING`, `TBD`, or `N/A`.
4. Add evidence links/paths and last passing CI run. Do not mark green based only on file existence.
5. Create focused feature tests for CRUD, authz/IDOR, state transitions, pagination, idempotency, transaction rollback and privacy.
6. Verify external services in staging: real payment sandbox, S3/private storage, malware scanner, SMTP, queue, MySQL migration, backup/restore and load tests.
7. Close P0 before production launch; obtain owner sign-off for all business decisions and operational readiness.

## Recommended repository location
`docs/audit/MASTER-BUSINESS-FLOWS.md`
`docs/audit/MODULE-CRUD-AUDIT-MATRIX.csv`
`docs/audit/FLOW-TEST-MATRIX.csv`

The generated package is not committed or pushed to GitHub.
