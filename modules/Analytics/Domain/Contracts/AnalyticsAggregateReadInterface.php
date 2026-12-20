<?php

declare(strict_types=1);

namespace Modules\Analytics\Domain\Contracts;

use DateTimeImmutable;

/**
 * Read contract for the dashboard aggregate projections over analytics_events
 * (ERN-5, external audit P1-2): the day-bucketed series and the top-actor
 * listing are SQL-shaped reads, so they belong to Infrastructure read
 * repositories — the Application read model orchestrates only.
 *
 * The write-side repository contract (AnalyticsEventRepositoryInterface)
 * intentionally stays minimal; this read contract is its aggregate-read
 * sibling. Rows are explicit projections; bound parameters only.
 *
 * @covers ANA-004
 */
interface AnalyticsAggregateReadInterface
{
    /**
     * Day-bucketed totals for one analytics name at/after $since, ordered by
     * day ASC.
     *
     * @return list<array{day: string, total: int}>
     */
    public function dailySeries(string $name, DateTimeImmutable $since): array;

    /**
     * Most active actors for one analytics name (actor ids only — never
     * emails or other identifiers), ordered by total DESC then actor_id ASC,
     * bounded by the caller's validated limit.
     *
     * @return list<array{actor_id: int, total: int}>
     */
    public function topActors(string $name, int $limit): array;
}
