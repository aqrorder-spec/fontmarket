<?php

declare(strict_types=1);

namespace Tests\Support\License;

use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;

/**
 * Feature/integration outbox spy (License module lanes): captures appended
 * domain events instead of dropping them (NullOutbox logs only). Lets
 * tests assert the "same transaction" append contract
 * (license.entitlement_granted / license.entitlement_status_changed)
 * without the Notification module.
 */
final class SpyOutbox implements OutboxInterface
{
    /** @var list<DomainEvent> */
    public array $events = [];

    public function append(DomainEvent $event): void
    {
        $this->events[] = $event;
    }

    /** @return list<string> event names in append order */
    public function eventNames(): array
    {
        return array_map(static fn (DomainEvent $event): string => $event->eventName(), $this->events);
    }

    /** @return list<DomainEvent> events with the given name, in append order */
    public function eventsByName(string $eventName): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (DomainEvent $event): bool => $event->eventName() === $eventName,
        ));
    }
}
