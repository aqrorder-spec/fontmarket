<?php

declare(strict_types=1);

namespace Modules\Creator\Domain\Events;

use Common\Events\DomainEvent;
use DateTimeImmutable;

/**
 * Creator approved event (PRD §8.4; CRT-003).
 *
 * CROSS-MODULE CONTRACT (binding): the Identity module subscribes to the
 * 'creator.application_approved' event name and adds the Shield `creator`
 * group to the payload user. The Creator module itself never touches
 * Shield, users tables, or groups (PRD §8.3).
 *
 * Appended to the outbox inside the same DB transaction as the decision
 * update (invariant 15). Payload contract (schema v1):
 * ['user_id' => int, 'application_id' => int].
 *
 * @covers CRT-003
 */
final class CreatorApproved extends DomainEvent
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
        return 'creator.application_approved';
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
