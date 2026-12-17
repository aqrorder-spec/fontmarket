# ADR-13: Views centralized in app/Views/{storefront,account,creator,admin}

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

Views centralized in app/Views/{storefront,account,creator,admin}.

## Rationale & consequences

1. PRD 27.3 names app/Views/admin/** and app/Views/storefront/** explicitly; module Presentation keeps controllers/requests only.
2. ViewModel-only render data; architecture tests assert no query/storage/network tokens in view files.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
