# ADR-9: MySQL FULLTEXT for MVP search behind SearchIndexingPort

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

MySQL FULLTEXT for MVP search behind SearchIndexingPort.

## Rationale & consequences

1. DEC-018 default; measured DB search first (PRD 15.3).
2. SearchIndexingPort seam allows Meilisearch/OpenSearch later without touching Catalog contract.
3. Indexing driven by Catalog domain events via queue (eventual consistency).

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
