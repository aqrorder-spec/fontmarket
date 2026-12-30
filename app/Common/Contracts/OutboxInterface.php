<?php

declare(strict_types=1);

namespace Common\Contracts;

use Common\Events\DomainEvent;

/**
 * Cross-module transactional outbox contract (ADR-0011; PRD §8.3, invariant 15).
 *
 * The Notification module owns the `outbox_events` table and implements this
 * interface; application handlers append domain events through it INSIDE the
 * same database transaction as the state change. The kernel binding
 * (app/Config/Services::outbox()) resolves the REAL Notification-module
 * implementation (Modules\Notification\Infrastructure\Outbox\DatabaseOutbox)
 * with the NullOutbox fallback applying only when the module tree is absent
 * (the landing the PM5-REM-01 batch recorded; docblock corrected by
 * PM-RIDER-01 §1.6e — the old "is bound until the Notification module lands"
 * wording described a pre-landing state).
 */
interface OutboxInterface
{
    /**
     * Append a domain event to the outbox in the current DB transaction.
     * The OutboxProcessor publishes it post-commit.
     */
    public function append(DomainEvent $event): void;
}
