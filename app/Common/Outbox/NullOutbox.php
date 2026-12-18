<?php

declare(strict_types=1);

namespace Common\Outbox;

use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;

/**
 * Fallback outbox binding until the Notification module lands (ADR-0011).
 * Drops events after logging — honest no-op so callers need no null checks.
 */
final class NullOutbox implements OutboxInterface
{
    public function append(DomainEvent $event): void
    {
        log_message(
            'info',
            '[outbox.null] event dropped (Notification module not installed): {name} aggregate={aggregate}',
            ['name' => $event->eventName(), 'aggregate' => (string) $event->aggregateId()],
        );
    }
}
