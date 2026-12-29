<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use DateTimeImmutable;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;

/**
 * In-memory analytics sink for the unit lane (mirrors the Cart/Checkout
 * fakes): stores AnalyticsEvent entities, assigns ids, and honors the
 * same semantics as the SQL implementation — inclusive counts
 * (occurred_at >= since) and strictly-older deletes (occurred_at < before).
 */
final class InMemoryAnalyticsEventRepository implements AnalyticsEventRepositoryInterface
{
    /** @var list<AnalyticsEvent> */
    private array $events = [];

    private int $nextId = 1;

    public function insert(AnalyticsEvent $event): int
    {
        // PM4-ANA-01: one event id, one fact — the SQL UNIQUE(event_id)
        // anchor's mirror (a redelivered event is a no-op answering the
        // existing id).
        if ($event->eventId !== null) {
            foreach ($this->events as $existing) {
                if ($existing->eventId === $event->eventId) {
                    return (int) $existing->id;
                }
            }
        }

        $id = $this->nextId++;

        $this->events[] = new AnalyticsEvent(
            $id,
            $event->eventName,
            $event->sourceModule,
            $event->occurredAt,
            $event->actorId,
            $event->correlationId,
            $event->payload,
            $event->createdAt,
            $event->eventId,
        );

        return $id;
    }

    public function findByEventId(string $eventId): ?AnalyticsEvent
    {
        foreach ($this->events as $event) {
            if ($event->eventId === $eventId) {
                return $event;
            }
        }

        return null;
    }

    public function countByName(string $name, DateTimeImmutable $since): int
    {
        return count($this->eventsMatching([$name], $since));
    }

    public function countByNames(array $names, DateTimeImmutable $since): int
    {
        return count($this->eventsMatching($names, $since));
    }

    public function countsGroupedByName(DateTimeImmutable $since): array
    {
        $totals = [];

        foreach ($this->eventsMatching(null, $since) as $event) {
            $totals[$event->eventName] = ($totals[$event->eventName] ?? 0) + 1;
        }

        ksort($totals);

        $rows = [];

        foreach ($totals as $name => $total) {
            $rows[] = ['event_name' => $name, 'total' => $total];
        }

        return $rows;
    }

    public function deleteOlderThan(DateTimeImmutable $before, int $limit): int
    {
        $deleted = 0;

        foreach ($this->events as $index => $event) {
            if ($deleted >= $limit) {
                break;
            }

            if ($event->occurredAt < $before) {
                unset($this->events[$index]);
                $deleted++;
            }
        }

        $this->events = array_values($this->events);

        return $deleted;
    }

    /**
     * @return list<AnalyticsEvent>
     */
    public function events(): array
    {
        return $this->events;
    }

    public function eventCount(): int
    {
        return count($this->events);
    }

    /**
     * @param list<string>|null $names NULL = any name
     *
     * @return list<AnalyticsEvent>
     */
    private function eventsMatching(?array $names, DateTimeImmutable $since): array
    {
        return array_values(array_filter(
            $this->events,
            static function (AnalyticsEvent $event) use ($names, $since): bool {
                if ($event->occurredAt < $since) {
                    return false;
                }

                return $names === null || in_array($event->eventName, $names, true);
            },
        ));
    }
}
