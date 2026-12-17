# ADR-2: MySQL 8.4 as primary database

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

MySQL 8.4 as primary database.

## Rationale & consequences

1. PRD DEC-003 suggested default; utf8mb4 collation supports international names (PRD 10.6).
2. MVP search uses MySQL FULLTEXT (ties to ADR-0009).
3. PostgreSQL remains a future ADR if query/JSON needs emerge.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
