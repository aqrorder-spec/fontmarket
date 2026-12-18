<?php

declare(strict_types=1);

namespace Tests\Support\Search;

use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;

/**
 * Search-lane outbox spy: captures appended domain events instead of
 * dropping them (NullOutbox logs only). Lets tests assert the SRC-004
 * SearchPerformed emission contract without the Notification module
 * (mirrors the Creator-lane SpyOutbox).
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
