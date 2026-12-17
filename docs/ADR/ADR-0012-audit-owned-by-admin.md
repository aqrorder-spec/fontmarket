# ADR-12: audit_logs owned by Admin module; AuditWriterInterface for writes

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

audit_logs owned by Admin module; AuditWriterInterface for writes.

## Rationale & consequences

1. Same ownership rule as ADR-0011: the cross-module contract `Common\Contracts\AuditWriterInterface` lives in the shared kernel; the Admin module owns `audit_logs` and implements the contract.
2. Until the Admin module lands, `Common\Audit\NullAuditWriter` is the registered fallback (no-op, logged) — no module depends on module install order.
3. Identity/moderation/finance/settings write audit rows through the contract.
4. Audit viewer is admin-gated (admin.audit.read permission).

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
