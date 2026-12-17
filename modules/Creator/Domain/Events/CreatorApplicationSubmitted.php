<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Creator application submitted event (PRD §8.4; CRT-001).
 *
 * Appended to the outbox inside the same DB transaction as the
 * application insert (invariant 15). Payload contract (schema v1):
 * ['user_id' => int, 'application_id' => int].
 *
 * @covers CRT-001
 */
final class CreatorApplicationSubmitted extends DomainEvent
{
    public function __construct(
        private readonly int $applicationId,
        private readonly int $userId,
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return 'creator.application_submitted';
    }

    public function aggregateId(): int
    {
        return $this->applicationId;
    }

    /**
     * @return array{user_id: int, application_id: int}
     */
    public function payload(): array
    {
        return [
            'user_id'       => $this->userId,
            'application_id' => $this->applicationId,
        ];
    }
}
