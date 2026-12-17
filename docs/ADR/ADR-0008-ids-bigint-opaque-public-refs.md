# ADR-8: BIGINT auto-increment PKs; opaque public references

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

BIGINT auto-increment PKs; opaque public references.

## Rationale & consequences

1. PRD 10.6: choose one consistent PK type via ADR.
2. Public surfaces use slug or base62 OpaqueId; internal FKs stay BIGINT.
3. Object keys always server-generated (STR-002).

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
