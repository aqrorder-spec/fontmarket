<?php

declare(strict_types=1);

namespace Modules\Analytics\Application\Contracts;

use DateTimeImmutable;

/**
 * Admin analytics read model (PRD §6.12 dashboards; ANA-004).
 *
 * Any-scope by design: callers gate ANALYTICS_READ (finance/admin
 * dashboards per the permission matrix) — Presentation performs the
 * permission check, never this query.
 */
interface AnalyticsDashboardQueryInterface
{
    /**
     * Totals per analytics event name at/after $since.
     *
     * @return array<string, int> name → count
     */
    public function eventCounts(DateTimeImmutable $since): array;

    /**
     * Day-bucketed totals for one analytics name at/after $since.
     *
     * @return array<string, int> 'Y-m-d' → count
     */
    public function dailySeries(string $name, DateTimeImmutable $since): array;

    /**
     * Most active actors for one analytics name.
     *
     * PII note: actor ids only — never emails or other identifiers.
     *
     * @param int $limit >= 1
     *
     * @return array<int, int> actor_id → count
     */
    public function topActors(string $name, int $limit = 10): array;
}
