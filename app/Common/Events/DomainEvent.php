<?php

declare(strict_types=1);

namespace Common\Events;

use DateTimeImmutable;

/**
 * Base domain event (PRD §8.4: events are committed facts, not commands).
 *
 * Events are appended to the outbox inside the same DB transaction as the
 * state change, then published after commit (transactional outbox, invariant 15).
 */
abstract class DomainEvent
{
    public readonly DateTimeImmutable $occurredAt;

    /** Schema version of the event payload shape. */
    public int|string $schemaVersion = 1;

    public function __construct(?DateTimeImmutable $occurredAt = null)
    {
        $this->occurredAt = $occurredAt ?? new DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** Stable event name, e.g. 'catalog.product_published'. */
    abstract public function eventName(): string;

    /** Aggregate root id the event refers to. */
    abstract public function aggregateId(): int|string;

    /** JSON-serializable payload (no PII/secrets - PRD §6.12). */
    abstract public function payload(): array;

    final public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
