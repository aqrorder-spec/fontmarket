# Analytics — Domain (PRD §6.12 ANA; REA-MAP §3 module 16)

Pure sink module: Analytics owns no state machine, emits no domain events
of its own, and never commands other modules. It appends one row per
recorded fact to `analytics_events` (1300 migration) and reads them back
for admin dashboards.

## Requirement ids (module-local, used in @covers tags)
- **ANA-001** wildcard sink — every kernel domain event becomes one row
- **ANA-002** best-effort recorder seam (PII scrubbed, correlation captured)
- **ANA-003** append-only storage contract
- **ANA-004** admin read model (counts, daily series, top actors)
- **ANA-005** retention prune (RETENTION_DAYS = 365, TBD PRD-silent)

## Contract
`Contracts/AnalyticsEventRepositoryInterface` — insert / countByName /
countByNames / countsGroupedByName / deleteOlderThan (batched). Rows are
immutable: no update path exists; retention deletes whole rows only.

## Event catalogue (reconciled 2026-12-18)
Recorded today through the wildcard subscription (NAME_MAP renames plus
passthrough — see `Config/AnalyticsRules`): order.*, payment.*,
checkout.*, license.entitlement_granted, delivery.download_*,
catalog.product_submitted_for_review / product_approved / product_published
/ search_performed, creator.application_*, asset.*, finance.*
(payouts; finance.refund_* emitted by Payment).

## Documented gaps (§6.12 minimum names with no domain event today)
`catalog.product_viewed`, `catalog.specimen_interacted`,
`cart.item_added`, `moderation.product_rejected`,
`delivery.download_failed` — wave-6 wires them at the emitting read paths
via `Application/Contracts/AnalyticsRecorderInterface`.

## PII discipline
Payloads are pseudonymous by design (ids, counters, slugs). The recorder
strips keys matching `/email|password|token|secret|url/i` before
persisting; correlation is captured from `Common\Log\CorrelationId::
current()` at record time (the kernel DomainEvent base carries no
correlation field; actors live in payload keys where present, extracted
as actor_id by the DomainEventRecorder).
