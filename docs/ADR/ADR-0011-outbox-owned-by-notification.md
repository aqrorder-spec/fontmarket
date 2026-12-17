# ADR-11: outbox_events owned by Notification module; OutboxInterface for appends

- Status: PROPOSED (Tech-lead baseline per client instruction; ratify at install gate)
- Date: 2026-12-18

## Decision

outbox_events owned by Notification module; OutboxInterface for appends.

## Rationale & consequences

1. PRD 8.3 forbids cross-module table writes; outbox is a cross-cutting reliable-messaging table.
2. The cross-module contract `Common\Contracts\OutboxInterface` lives in the shared kernel (sequencing-safe); the Notification module owns `outbox_events` and implements the contract.
3. Until the Notification module lands, `Common\Outbox\NullOutbox` is the registered fallback (events dropped, logged) — no module depends on module install order.
4. OutboxProcessor queue job publishes in-process to subscribers (notification, analytics, search).

## References

- PRD: docs/PRD-v2.1.md; ledger: docs/SDD_LEDGER.md (section 1); map: docs/REA-MAP.md.
