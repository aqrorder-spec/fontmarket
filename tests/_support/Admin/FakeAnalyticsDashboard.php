<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use DateTimeImmutable;
use Modules\Analytics\Application\Contracts\AnalyticsDashboardQueryInterface;

/**
 * Canned AnalyticsDashboardQuery for the dashboard tile unit test — only
 * eventCounts() is consumed by DashboardController::assembleTiles(); the
 * series/actor methods return empty (never called on this path).
 */
final class FakeAnalyticsDashboard implements AnalyticsDashboardQueryInterface
{
    /** @var array<string, int> event name → count */
    public array $counts = [
        'page.view'        => 120,
        'product.preview' => 45,
    ];

    public function eventCounts(DateTimeImmutable $since): array
    {
        return $this->counts;
    }

    public function dailySeries(string $name, DateTimeImmutable $since): array
    {
        return [];
    }

    public function topActors(string $name, int $limit = 10): array
    {
        return [];
    }
}
