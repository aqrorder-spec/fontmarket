<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Minimal fixed-fact domain event for the Analytics unit lane (payload /
 * aggregate id / occurredAt fully controlled by the test).
 */
final class StubDomainEvent extends DomainEvent
{
    /**
     * @param array<string, mixed> $payload
     */
    public function __construct(
        private readonly string $name,
        private readonly array $payload,
        private readonly int|string $aggregateId = 1,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return $this->name;
    }

    public function aggregateId(): int|string
    {
        return $this->aggregateId;
    }

    public function payload(): array
    {
        return $this->payload;
    }
}
