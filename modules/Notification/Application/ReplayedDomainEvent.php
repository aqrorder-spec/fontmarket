<?php

declare(strict_types=1);

namespace Modules\Notification\Application;

use Common\Events\DomainEvent;
use DateTimeImmutable;
use Modules\Notification\Domain\Entities\OutboxEvent;

/**
 * Replay carrier: an outbox_events row re-materialized as a DomainEvent so
 * subscribers receive the SAME event-name/payload contract they would have
 * seen on a live dispatch (ADR-0011 post-commit publication).
 *
 * Final + carries the outbox row id: notification delivery bookkeeping
 * (notification_attempts.outbox_event_id) is only possible on the replay
 * path — live in-transaction events are not yet durable facts.
 */
final class ReplayedDomainEvent extends DomainEvent
{
    public function __construct(
        public readonly int $outboxEventId,
        private readonly string $replayName,
        private readonly string $replayAggregateId,
        private readonly array $replayPayload,
        int $schemaVersion,
        DateTimeImmutable $occurredAt,
        public readonly ?string $eventId = null,
    ) {
        parent::__construct($occurredAt);
        $this->schemaVersion = $schemaVersion;
    }

    /** Rehydrate from a persisted row (payload already decoded). */
    public static function fromOutboxEvent(OutboxEvent $event): self
    {
        return new self(
            (int) $event->id,
            $event->eventName,
            $event->aggregateId,
            $event->payload,
            $event->schemaVersion,
            new DateTimeImmutable($event->occurredAt),
            $event->eventId,
        );
    }

    public function eventName(): string
    {
        return $this->replayName;
    }

    public function aggregateId(): int|string
    {
        // Rows store the stringified aggregate id; the kernel contract allows
        // int|string, and consumers cast per their own payload contract.
        return $this->replayAggregateId;
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return $this->replayPayload;
    }

    /** PM4-ANA-01: the outbox row's UNIQUE event id — the replayed fact's identity. */
    public function eventId(): ?string
    {
        return $this->eventId;
    }
}
