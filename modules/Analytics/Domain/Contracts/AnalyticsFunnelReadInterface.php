<?php

declare(strict_types=1);

namespace Modules\Analytics\Domain\Contracts;

use DateTimeImmutable;

/**
 * Read contract for the conversion-funnel projection over analytics_events
 * (Phase-6 deliverable "Analytics funnel dan report"; PRD §17 Phase 6).
 *
 * Sibling of AnalyticsAggregateReadInterface (ERN-5 posture): the
 * funnel-shaped SQL belongs to an Infrastructure read repository; the
 * Application read model orchestrates step order, conversion ratios and
 * validated bounds only. Rows are explicit projections; bound parameters
 * only (dynamic IN-lists are built as placeholders, never string-spliced).
 *
 * The funnel is a SESSIONLESS volume funnel: analytics_events carries
 * actor_id + correlation_id but no session key, so the honest projection
 * is per-step event volumes inside the window — stage-volume ratios, not
 * per-visitor cohorting (documented limitation, no session stitching).
 *
 * @covers ANA-004
 */
interface AnalyticsFunnelReadInterface
{
    /**
     * Per-name totals inside the window, ordered by event name.
     *
     * @param list<string> $names
     *
     * @return list<array{event_name: string, total: int}>
     */
    public function totalsForNames(array $names, DateTimeImmutable $since): array;

    /**
     * Day-bucketed per-name totals inside the window, ordered by day ASC
     * then event name (DATE() grouping — portable across MySQL 8 and the
     * SQLite test lane, the dailySeries precedent).
     *
     * @param list<string> $names
     *
     * @return list<array{day: string, event_name: string, total: int}>
     */
    public function dailyTotalsForNames(array $names, DateTimeImmutable $since): array;
}
