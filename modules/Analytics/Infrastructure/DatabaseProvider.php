<?php

declare(strict_types=1);

namespace Modules\Analytics\Infrastructure;

use Modules\Analytics\Application\Commands\PruneAnalytics;
use Modules\Analytics\Application\Contracts\AnalyticsDashboardQueryInterface;
use Modules\Analytics\Application\Contracts\AnalyticsFunnelQueryInterface;
use Modules\Analytics\Application\Queries\AnalyticsDashboardQuery;
use Modules\Analytics\Application\Queries\AnalyticsFunnelQuery;
use Modules\Analytics\Application\Recorder\AnalyticsRecorder;
use Modules\Analytics\Application\Recorder\DomainEventRecorder;
use Modules\Analytics\Domain\Contracts\AnalyticsAggregateReadInterface;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Domain\Contracts\AnalyticsFunnelReadInterface;

/**
 * Wiring point for the Analytics module services (mirrors Search's
 * DatabaseProvider). All services are stateless; shared-instance caching
 * lives in Config\Services.
 */
final class DatabaseProvider
{
    public static function analyticsEventRepository(): AnalyticsEventRepositoryInterface
    {
        return new DatabaseAnalyticsEventRepository();
    }

    /**
     * Concrete AnalyticsRecorder — the implementation of the cross-module
     * AnalyticsRecorderInterface seam (wave-6 read-path wiring calls
     * Config\Services::analyticsRecorder()->record(...)).
     */
    public static function analyticsRecorder(): AnalyticsRecorder
    {
        return new AnalyticsRecorder(self::analyticsEventRepository());
    }

    public static function domainEventRecorder(): DomainEventRecorder
    {
        return new DomainEventRecorder(self::analyticsRecorder());
    }

    /**
     * Aggregate read repository (ERN-5): the day-bucketed/top-actor SQL
     * lives here, not in the Application read model.
     */
    public static function analyticsAggregateRead(): AnalyticsAggregateReadInterface
    {
        return new DatabaseAnalyticsAggregateRead();
    }

    public static function analyticsDashboardQuery(): AnalyticsDashboardQueryInterface
    {
        return new AnalyticsDashboardQuery(
            self::analyticsEventRepository(),
            self::analyticsAggregateRead(),
        );
    }

    /**
     * Funnel read repository (Phase-6 funnel/report) — the funnel-shaped
     * SQL lives here, not in the Application read model (ERN-5 posture).
     */
    public static function analyticsFunnelRead(): AnalyticsFunnelReadInterface
    {
        return new DatabaseAnalyticsFunnelRead();
    }

    public static function analyticsFunnelQuery(): AnalyticsFunnelQueryInterface
    {
        return new AnalyticsFunnelQuery(self::analyticsFunnelRead());
    }

    public static function pruneAnalytics(): PruneAnalytics
    {
        return new PruneAnalytics(self::analyticsEventRepository());
    }
}
