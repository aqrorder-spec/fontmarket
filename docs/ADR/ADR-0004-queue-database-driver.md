# ADR-4: codeigniter4/queue with database driver for MVP

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

codeigniter4/queue with database driver for MVP.

## Rationale & consequences

1. DEC-017 default; avoids Redis operational dependency in MVP.
2. Jobs: outbox publish, asset scan, notification dispatch, search index, cart cleanup.
3. Redis-backed driver swap later isolated to config; retry/backoff per package defaults; failed_jobs retained.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
