# ADR-10: Money as integer minor units + ISO-4217 currency code

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

Money as integer minor units + ISO-4217 currency code.

## Rationale & consequences

1. PRD 6.9 forbids float money; Common\Money\Money value object.
2. Every money column: amount_minor BIGINT + currency CHAR(3).
3. Order snapshots copy currency explicitly (invariant 3).

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
