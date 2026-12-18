<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;

/**
 * Outbox spy (unit lane): records appended domain events in order.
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
     * @return list<string>
     */
    public function names(): array
    {
        return array_map(static fn (DomainEvent $event): string => $event->eventName(), $this->events);
    }
}
