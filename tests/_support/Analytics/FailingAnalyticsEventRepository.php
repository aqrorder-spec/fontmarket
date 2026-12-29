<?php

declare(strict_types=1);

namespace Tests\Support\Analytics;

use DateTimeImmutable;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;
use RuntimeException;

/**
 * Sink that always fails on insert — proves the best-effort swallow
 * contract of AnalyticsRecorder/DomainEventRecorder.
 */
final class FailingAnalyticsEventRepository implements AnalyticsEventRepositoryInterface
{
    public int $inserted = 0;

    public function insert(AnalyticsEvent $event): int
    {
        $this->inserted++;

        throw new RuntimeException('analytics sink down');
    }

    public function findByEventId(string $eventId): ?AnalyticsEvent
    {
        return null;
    }

    public function countByName(string $name, DateTimeImmutable $since): int
    {
        return 0;
    }

    public function countByNames(array $names, DateTimeImmutable $since): int
    {
        return 0;
    }

    public function countsGroupedByName(DateTimeImmutable $since): array
    {
        return [];
    }

    public function deleteOlderThan(DateTimeImmutable $before, int $limit): int
    {
        return 0;
    }
}
