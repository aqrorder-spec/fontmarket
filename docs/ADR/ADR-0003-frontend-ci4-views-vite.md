# ADR-3: Server-rendered CI4 views + Vite, progressive enhancement

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

Server-rendered CI4 views + Vite, progressive enhancement.

## Rationale & consequences

1. DEC-004 suggested default; SEO-first storefront (PRD 16.5); SSR content for crawlers.
2. JS limited to progressive enhancement (PRD 27.1); Vite manifest bridge for assets; no SPA in MVP.
3. Separate frontend (React/Next) would need its own ADR per PRD 16.1.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
