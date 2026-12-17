# ADR-7: ObjectStorageInterface: local adapter default; S3 adapter with hand-rolled SigV4

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

ObjectStorageInterface: local adapter default; S3 adapter with hand-rolled SigV4.

## Rationale & consequences

1. DEC-015 provider/region is OPEN; interface isolates provider choice.
2. Local adapter stores under writable/storage/{public,private} with deny .htaccess - safe dev default.
3. S3 adapter implements AWS SigV4 signing in pure PHP (no aws-sdk dependency) for PUT/GET/presign; covered by unit tests; only enabled by env config.

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
