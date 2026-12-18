<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;

/**
 * Feature-test outbox spy (Checkout module lanes): captures appended
 * domain events instead of dropping them (NullOutbox logs only). Lets
 * tests assert the "same transaction" append contract (checkout.started
 * / checkout.confirmed) without the Notification module — mirrors the
 * Order/Catalog spies.
 */
final class SpyOutbox implements OutboxInterface
{
    /** @var list<DomainEvent> */
    public array $events = [];

    public function append(DomainEvent $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return list<string> event names in append order
     */
    public function eventNames(): array
    {
        return array_map(static fn (DomainEvent $event): string => $event->eventName(), $this->events);
    }
}
