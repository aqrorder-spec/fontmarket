<?php

declare(strict_types=1);

namespace Tests\Support\Payment;

use Common\Contracts\OutboxInterface;
use Common\Events\DomainEvent;

/**
 * Outbox spy for the Payment module test lanes: captures appended domain
 * events instead of dropping them (NullOutbox logs only). Lets tests
 * assert the "same transaction" append contract without the
 * Notification module — mirrors the Order/Catalog spies.
 */
final class SpyOutbox implements OutboxInterface
{
    /** @var list<DomainEvent> */
    public array $events = [];

    /** Session-19 failure-injection seam: throw on append (F-09 lane). */
    public bool $failOnAppend = false;

    public function append(DomainEvent $event): void
    {
        if ($this->failOnAppend) {
            throw new \RuntimeException('scripted outbox append failure');
        }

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
