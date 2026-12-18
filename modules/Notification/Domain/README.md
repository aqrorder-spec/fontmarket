# Notification — Domain

Notification is the platform's **message-delivery sink** (PRD §6.13 NOT;
REA-MAP §3 module 15; ADR-0011). It owns:

- `outbox_events` — the transactional outbox storage backing the kernel
  contract `Common\Contracts\OutboxInterface` (the real implementation is
  `Modules\Notification\Infrastructure\Outbox\DatabaseOutbox`;
  `Common\Outbox\NullOutbox` remains the kernel fallback binding until the
  app-level rewiring lands).
- `notification_templates` — versioned email templates
  (UNIQUE(template_key, version); latest wins, history kept inactive).
- `notification_attempts` — the email delivery log per outbox row.

## No outgoing domain events

The module **emits no domain events** — it is a sink, not a source. Every
REA-MAP event flow terminates here (replay → email delivery bookkeeping);
publishing new events from inside a notification handler would feed the
outbox it is draining.

## Contents

- `Enums/OutboxStatus` — pending → processing → processed | failed (retry
  backoff to pending; failed is terminal after OUTBOX_MAX_ATTEMPTS).
- `Enums/AttemptStatus` — sent | failed | skipped.
- `Entities/` — immutable row snapshots (`fromRow`/`toArray`/`with*`).
- `Contracts/` — repository interfaces (drain side; append lives in
  `Infrastructure\Outbox\DatabaseOutbox`).
- `Exceptions/` — TemplateNotFound (explicit lookups), OutboxRowNotFound
  (stale mutation targets).

The replay carrier `ReplayedDomainEvent` and the application services live
under `Application/` (see that folder). Templates ship EMPTY of business
copy (DEC-013) — neutral code fallbacks cover absent template rows.
