<?php

declare(strict_types=1);

namespace Modules\Delivery\Config;

use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Delivery\Application\Commands\RedeemGrant;
use Modules\Delivery\Application\Commands\RequestDownload;
use Modules\Delivery\Application\Contracts\DownloadGrantQueryInterface;
use Modules\Delivery\Application\Queries\DeliveryStatsQuery;
use Modules\Delivery\Application\Queries\EntitlementAuthorizationQuery;
use Modules\Delivery\Domain\Contracts\DownloadEventRepositoryInterface;
use Modules\Delivery\Domain\Contracts\DownloadGrantRepositoryInterface;
use Modules\Delivery\Infrastructure\DatabaseProvider;

/**
 * Delivery module service registration (STR-008/STR-009), invoked once at
 * pre_system by app/Config/Services::registerModules().
 *
 * register() registers shared services/factories only — Delivery only
 * EMITS domain events (delivery.download_requested /
 * delivery.download_completed through the transactional outbox), so this
 * registrar subscribes to NOTHING (no inbound handlers; mirrors the
 * Search module's registrar shape).
 *
 * The FROZEN-SEAM REBIND: Asset's EntitlementQueryInterface
 * (authorizeDownload — the STR-008/STR-009 download authorization seam)
 * is implemented by Delivery's EntitlementAuthorizationQuery. The rebind
 * below rewrites Asset's binding map BEFORE any resolution:
 * app/Config/Services::registerModules() runs register() at pre_system,
 * and Asset's entitlementQuery factory resolves its $bindings map
 * lazily at FIRST resolution (default NullEntitlementQuery until then),
 * so this rebind precedes first use — no resolution ordering hazard.
 *
 * @covers STR-008 STR-009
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
            'downloadGrantRepository',
            static fn (): DownloadGrantRepositoryInterface
                => DatabaseProvider::downloadGrantRepository(),
        );

        self::factory(
            'downloadEventRepository',
            static fn (): DownloadEventRepositoryInterface
                => DatabaseProvider::downloadEventRepository(),
        );

        self::factory(
            'entitlementAuthorizationQuery',
            static fn (): EntitlementQueryInterface
                => DatabaseProvider::entitlementAuthorizationQuery(),
        );

        self::factory(
            'requestDownload',
            static fn (): RequestDownload
                => DatabaseProvider::requestDownload(),
        );

        self::factory(
            'redeemGrant',
            static fn (): RedeemGrant
                => DatabaseProvider::redeemGrant(),
        );

        self::factory(
            'downloadGrantQuery',
            static fn (): DownloadGrantQueryInterface
                => DatabaseProvider::downloadGrantQuery(),
        );

        self::factory(
            'deliveryStatsQuery',
            static fn (): DeliveryStatsQuery
                => DatabaseProvider::deliveryStatsQuery(),
        );

        // ------------------------------------------------------------
        // Frozen-seam rebind (see class docblock): Delivery implements
        // Asset's EntitlementQueryInterface; Asset's lazy factory reads
        // its bindings map at first resolution, which happens strictly
        // after pre_system, so the rebind precedes first use.
        // ------------------------------------------------------------
        \Modules\Asset\Config\Services::bind(
            EntitlementQueryInterface::class,
            EntitlementAuthorizationQuery::class,
        );
    }

    // ----------------------------------------------------------------
    // Module services (lazy factories; CI4 'services' alias resolves
    // service('downloadGrantRepository') etc. here)
    // ----------------------------------------------------------------

    public static function downloadGrantRepository(bool $fresh = false): DownloadGrantRepositoryInterface
    {
        return self::resolve('downloadGrantRepository', DownloadGrantRepositoryInterface::class, $fresh);
    }

    public static function downloadEventRepository(bool $fresh = false): DownloadEventRepositoryInterface
    {
        return self::resolve('downloadEventRepository', DownloadEventRepositoryInterface::class, $fresh);
    }

    /**
     * The STR-008/STR-009 seam implementation (Asset's frozen
     * EntitlementQueryInterface, bound above).
     */
    public static function entitlementAuthorizationQuery(bool $fresh = false): EntitlementQueryInterface
    {
        return self::resolve('entitlementAuthorizationQuery', EntitlementQueryInterface::class, $fresh);
    }

    public static function requestDownload(bool $fresh = false): RequestDownload
    {
        return self::resolve('requestDownload', RequestDownload::class, $fresh);
    }

    public static function redeemGrant(bool $fresh = false): RedeemGrant
    {
        return self::resolve('redeemGrant', RedeemGrant::class, $fresh);
    }

    public static function downloadGrantQuery(bool $fresh = false): DownloadGrantQueryInterface
    {
        return self::resolve('downloadGrantQuery', DownloadGrantQueryInterface::class, $fresh);
    }

    public static function deliveryStatsQuery(bool $fresh = false): DeliveryStatsQuery
    {
        return self::resolve('deliveryStatsQuery', DeliveryStatsQuery::class, $fresh);
    }

    // ----------------------------------------------------------------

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
