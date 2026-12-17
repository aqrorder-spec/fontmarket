# ADR-5: CodeIgniter Shield for authentication, sessions, groups

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

CodeIgniter Shield for authentication, sessions, groups.

## Rationale & consequences

1. PRD AUTH section mandates Shield; no custom password/session code.
2. Groups: buyer, creator, moderator, finance, admin; granular permissions per docs/permission-matrix.md.
3. Shield's own migrations create users tables; our Identity module only adds user_profiles glue.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
