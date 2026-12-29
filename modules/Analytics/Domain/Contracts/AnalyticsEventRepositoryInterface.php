<?php

declare(strict_types=1);

namespace Modules\Analytics\Domain\Contracts;

use DateTimeImmutable;
use Modules\Analytics\Domain\Entities\AnalyticsEvent;

/**
 * Append-only sink for analytics event rows (PRD §6.12 ANA; ANA-003).
 *
 * Rows are immutable facts: insert only, no update path; retention prune
 * deletes whole rows in bounded batches. Reads are explicit projections
 * (no SELECT *).
 */
interface AnalyticsEventRepositoryInterface
{
    /**
     * Append one row; returns the inserted id. Never mutates rows.
     *
     * PM4-ANA-01: a row whose event_id already exists is a REDELIVERED fact
     * (the outbox delivers at least once) — a NO-OP that answers the EXISTING
     * row's id; never a second fact, never an error.
     */
    public function insert(AnalyticsEvent $event): int;

    /** The fact recorded for one outbox event id (the idempotency anchor's re-read). */
    public function findByEventId(string $eventId): ?AnalyticsEvent;

    /**
     * Rows recorded for one analytics name at/after $since.
     */
    public function countByName(string $name, DateTimeImmutable $since): int;

    /**
     * Total rows across the given analytics names at/after $since.
     *
     * @param list<string> $names
     */
    public function countByNames(array $names, DateTimeImmutable $since): int;

    /**
     * Grouped totals at/after $since, ordered by event name.
     *
     * @return list<array{event_name: string, total: int}>
     */
    public function countsGroupedByName(DateTimeImmutable $since): array;

    /**
     * Batched delete of rows strictly older than $before (retention
     * prune). Returns the number of rows deleted by this batch call.
     */
    public function deleteOlderThan(DateTimeImmutable $before, int $limit): int;
}
