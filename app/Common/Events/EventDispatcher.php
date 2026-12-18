<?php

declare(strict_types=1);

namespace Common\Events;

/**
 * In-process synchronous dispatcher used by the OutboxProcessor.
 *
 * Subscribers are plain callables or [class, method] pairs registered once
 * during bootstrap. Notification/Analytics/Search hooks subscribe here.
 */
final class EventDispatcher
{
    /** @var array<string, list<callable(DomainEvent): void>> */
    private array $subscribers = [];

    /** @var list<callable(DomainEvent): void> */
    private array $wildcard = [];

    public function subscribe(string $eventName, callable $handler): void
    {
        $this->subscribers[$eventName][] = $handler;
    }

    public function subscribeToAll(callable $handler): void
    {
        $this->wildcard[] = $handler;
    }

    public function dispatch(DomainEvent $event): void
    {
        foreach ($this->wildcard as $handler) {
            $handler($event);
        }

        foreach ($this->subscribers[$event->eventName()] ?? [] as $handler) {
            $handler($event);
        }
    }

    public function dispatchAll(array $events): void
    {
        foreach ($events as $event) {
            $this->dispatch($event);
        }
    }
}
