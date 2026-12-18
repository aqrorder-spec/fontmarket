<?php

declare(strict_types=1);

namespace Common\Contracts;

use Common\Events\DomainEvent;

/**
 * Cross-module transactional outbox contract (ADR-0011; PRD §8.3, invariant 15).
 *
 * The Notification module owns the `outbox_events` table and implements this
 * interface; application handlers append domain events through it INSIDE the
 * same database transaction as the state change. `Common\Outbox\NullOutbox`
 * is bound until the Notification module lands.
 */
interface OutboxInterface
{
    /**
     * Append a domain event to the outbox in the current DB transaction.
     * The OutboxProcessor publishes it post-commit.
     */
    public function append(DomainEvent $event): void;
}
