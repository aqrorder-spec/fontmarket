<?php

declare(strict_types=1);

namespace Modules\Analytics\Config;

use Common\Events\DomainEvent;
use Modules\Analytics\Application\Commands\PruneAnalytics;
use Modules\Analytics\Application\Contracts\AnalyticsDashboardQueryInterface;
use Modules\Analytics\Application\Contracts\AnalyticsRecorderInterface;
use Modules\Analytics\Application\Recorder\DomainEventRecorder;
use Modules\Analytics\Domain\Contracts\AnalyticsEventRepositoryInterface;
use Modules\Analytics\Infrastructure\DatabaseProvider;

/**
 * Analytics module service registration (PRD §6.12 ANA; REA-MAP §3
 * module 16), invoked once at pre_system by app/Config/Services::
 * registerModules().
 *
 * PRD §6.12 minimum names NOT derivable from current domain events —
 * the documented GAP list (wave-6 wires them at the emitting read paths
 * through AnalyticsRecorderInterface; see AnalyticsRules::NOT_DERIVABLE):
 *   catalog.product_viewed, catalog.specimen_interacted, cart.item_added,
 *   moderation.product_rejected, delivery.download_failed
 *
 * Wildcard sink: every published domain event becomes one analytics row
 * (mapped through AnalyticsRules::NAME_MAP; default passthrough). The
 * recorder call is wrapped in try/Throwable inside
 * DomainEventRecorder::recordDomainEvent, so recording can never break
 * the dispatcher loop.
 *
 * @covers ANA-001 ANA-002
 */
final class Services
{
    /** @var array<string, \Closure(): object> lazy factories by service name */
    private static array $factories = [];

    /** @var array<string, object> resolved shared instances */
    private static array $shared = [];

    public static function register(): void
    {
        self::factory(
            'analyticsEventRepository',
            static fn (): AnalyticsEventRepositoryInterface
                => DatabaseProvider::analyticsEventRepository(),
        );

        self::factory(
            'analyticsRecorder',
            static fn (): AnalyticsRecorderInterface
                => DatabaseProvider::analyticsRecorder(),
        );

        self::factory(
            'domainEventRecorder',
            static fn (): DomainEventRecorder
                => DatabaseProvider::domainEventRecorder(),
        );

        self::factory(
            'analyticsDashboardQuery',
            static fn (): AnalyticsDashboardQueryInterface
                => DatabaseProvider::analyticsDashboardQuery(),
        );

        self::factory(
            'pruneAnalytics',
            static fn (): PruneAnalytics
                => DatabaseProvider::pruneAnalytics(),
        );

        // ------------------------------------------------------------
        // Wildcard sink (PRD §6.12): every domain event dispatched by
        // the kernel EventDispatcher is recorded. DomainEventRecorder::
        // recordDomainEvent wraps its whole body in try/Throwable, so
        // a recorder failure can never break the dispatcher.
        // ------------------------------------------------------------

        service('eventDispatcher')->subscribeToAll(
            static function (DomainEvent $event): void {
                self::domainEventRecorder()->recordDomainEvent($event);
            },
        );
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; the 'services' alias resolves
    // service('analyticsRecorder') / service('analyticsDashboardQuery')
    // etc. here). Accessors self-bootstrap defensively: if the central
    // aggregator (app/Config/Services::registerModules) has not run yet,
    // the first accessor call registers the module exactly once.
    // ----------------------------------------------------------------

    public static function analyticsEventRepository(bool $fresh = false): AnalyticsEventRepositoryInterface
    {
        self::ensureRegistered();

        return self::resolve('analyticsEventRepository', AnalyticsEventRepositoryInterface::class, $fresh);
    }

    /**
     * Cross-module recording seam (AnalyticsRecorderInterface).
     */
    public static function analyticsRecorder(bool $fresh = false): AnalyticsRecorderInterface
    {
        self::ensureRegistered();

        return self::resolve('analyticsRecorder', AnalyticsRecorderInterface::class, $fresh);
    }

    public static function domainEventRecorder(bool $fresh = false): DomainEventRecorder
    {
        self::ensureRegistered();

        return self::resolve('domainEventRecorder', DomainEventRecorder::class, $fresh);
    }

    /**
     * Admin read model (callers gate ANALYTICS_READ).
     */
    public static function analyticsDashboardQuery(bool $fresh = false): AnalyticsDashboardQueryInterface
    {
        self::ensureRegistered();

        return self::resolve('analyticsDashboardQuery', AnalyticsDashboardQueryInterface::class, $fresh);
    }

    public static function pruneAnalytics(bool $fresh = false): PruneAnalytics
    {
        self::ensureRegistered();

        return self::resolve('pruneAnalytics', PruneAnalytics::class, $fresh);
    }

    // ----------------------------------------------------------------

    /**
     * Idempotent self-bootstrap: register() fills $factories, so it only
     * ever runs once per process (the aggregator path and this defensive
     * path can never double-subscribe the wildcard sink).
     */
    private static function ensureRegistered(): void
    {
        if (self::$factories === []) {
            self::register();
        }
    }

    private static function factory(string $name, \Closure $make): void
    {
        self::$factories[$name] = $make;
    }

    private static function resolve(string $name, string $expected, bool $fresh): object
    {
        if ($fresh) {
            unset(self::$shared[$name]);
        }

        if (! isset(self::$shared[$name])) {
            $make = self::$factories[$name] ?? null;

            if ($make === null) {
                throw new \RuntimeException(sprintf('Service "%s" is not registered.', $name));
            }

            self::$shared[$name] = $make();
        }

        $service = self::$shared[$name];

        if (! $service instanceof $expected) {
            throw new \RuntimeException(sprintf('Service "%s" does not implement %s.', $name, $expected));
        }

        return $service;
    }
}
