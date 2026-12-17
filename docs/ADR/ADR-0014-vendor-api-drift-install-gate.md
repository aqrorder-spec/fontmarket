# ADR-14: Vendor API drift risk handled by owner install gate

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

Vendor API drift risk handled by owner install gate.

## Rationale & consequences

1. Code authored against documented CI4/Shield public APIs without vendor present (authoring env has no PHP).
2. First owner action: composer install; php spark migrate; vendor/bin/phpunit - drift surfaces there.
3. Any API mismatch is a bug-fix task, not an architecture change.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
