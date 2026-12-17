# ADR-1: PHP 8.4 + CodeIgniter 4.7.x (composer-locked)

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

PHP 8.4 + CodeIgniter 4.7.x (composer-locked).

## Rationale & consequences

1. Baseline per PRD section 23.1 (client-approved 'PRD suggestion' baseline).
2. Framework locked via composer.json caret constraint; exact 4.7.x pin verified at the owner install gate (see ADR-0014).
3. No custom framework shim; vendor/ never committed.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
