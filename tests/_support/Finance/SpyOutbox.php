<?php

declare(strict_types=1);

namespace Tests\Support\Finance;

use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;

/**
 * Feature-test outbox spy (Finance module lanes): captures appended domain
 * events instead of dropping them (NullOutbox logs only). Lets tests
 * assert 'finance.payout_requested' / 'finance.payout_completed' emissions
 * without the Notification module — mirrors the Order spy.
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
