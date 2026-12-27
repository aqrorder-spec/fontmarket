<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Time\Clock;
use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Delivery\Application\Commands\RedeemGrant;
use Modules\Delivery\Application\Commands\RequestDownload;
use Modules\Delivery\Application\Contracts\ProductTitleQueryInterface;
use Modules\Delivery\Application\Contracts\DeliveryPolicyInterface;
use Modules\Delivery\Application\Contracts\DownloadGrantQueryInterface;
use Modules\Delivery\Application\Queries\DeliveryStatsQuery;
use Modules\Delivery\Application\Queries\DownloadGrantQuery;
use Modules\Delivery\Application\Queries\EntitlementAuthorizationQuery;
use Modules\Delivery\Domain\Contracts\DownloadEventRepositoryInterface;
use Modules\Delivery\Domain\Contracts\DownloadGrantRepositoryInterface;
use Modules\Delivery\Infrastructure\Models\DownloadEventModel;
use Modules\Delivery\Infrastructure\Models\DownloadGrantModel;
use Modules\Delivery\Infrastructure\Repositories\DatabaseDownloadEventRepository;
use Modules\Delivery\Infrastructure\Repositories\DatabaseDownloadGrantRepository;
use Modules\License\Application\Contracts\EntitlementQueryInterface as LicenseEntitlementQueryInterface;

/**
 * Delivery module wiring factory (Search/Catalog DatabaseProvider pattern:
 * static closures resolving from the CI4 service container / db()).
 *
 * Cross-module dependencies (License entitlement query, Asset version
 * repository + storage adapter) resolve through the guarded providers in
 * THIS namespace — the only PHP-level coupling points to sibling modules.
 *
 * @covers STR-008 STR-009
 */
final class DatabaseProvider
{
    public static function downloadGrantRepository(): DownloadGrantRepositoryInterface
    {
        return new DatabaseDownloadGrantRepository(
            new DownloadGrantModel(),
            self::clock(),
        );
    }

    public static function downloadEventRepository(): DownloadEventRepositoryInterface
    {
        return new DatabaseDownloadEventRepository(
            new DownloadEventModel(),
            self::clock(),
        );
    }

    /**
     * The frozen-seam implementation (bound into Asset's registrar by
     * Modules\Delivery\Config\Services::register()).
     */
    public static function entitlementAuthorizationQuery(): EntitlementQueryInterface
    {
        return new EntitlementAuthorizationQuery(
            LicenseEntitlementProvider::entitlementQuery(),
            self::downloadGrantRepository(),
            self::clock(),
            self::deliveryPolicy(),
        );
    }

    /**
     * SET-001 (wave 4): the live download policy — the persisted
     * Marketplace.downloadAttemptLimit/downloadUrlTtlSeconds enforced at
     * execution time (DeliveryRules constants remain the fallback).
     */
    public static function deliveryPolicy(): DeliveryPolicyInterface
    {
        return new SettingsBackedDeliveryPolicy();
    }

    public static function requestDownload(): RequestDownload
    {
        return new RequestDownload(
            self::downloadGrantRepository(),
            self::downloadEventRepository(),
            self::entitlementAuthorizationQuery(),
            LicenseEntitlementProvider::entitlementQuery(),
            AssetServicesProvider::assetVersionRepository(),
            AssetServicesProvider::storageAdapter(),
            self::outbox(),
            self::auditWriter(),
            self::clock(),
            self::deliveryPolicy(),
            self::productTitleQuery(),
        );
    }

    public static function redeemGrant(): RedeemGrant
    {
        return new RedeemGrant(
            self::downloadGrantRepository(),
            self::downloadEventRepository(),
            AssetServicesProvider::assetVersionRepository(),
            self::auditWriter(),
            self::clock(),
            self::productTitleQuery(),
        );
    }

    /**
     * S3-M08 (AST-S3-08): the trusted product-metadata lookup for the
     * buyer download filename (asset_versions -> product_assets ->
     * products.display_name).
     */
    public static function productTitleQuery(): ProductTitleQueryInterface
    {
        return new DatabaseProductTitleQuery();
    }

    public static function downloadGrantQuery(): DownloadGrantQueryInterface
    {
        return new DownloadGrantQuery(
            self::downloadGrantRepository(),
        );
    }

    public static function deliveryStatsQuery(): DeliveryStatsQuery
    {
        return new DeliveryStatsQuery(
            self::downloadEventRepository(),
        );
    }

    // ----------------------------------------------------------------
    // Shared kernel services (guarded resolution)
    // ----------------------------------------------------------------

    private static function clock(): Clock
    {
        $clock = service('clock');

        if (! $clock instanceof Clock) {
            throw new \RuntimeException('The clock service is not bound to a Common\\Time\\Clock implementation.');
        }

        return $clock;
    }

    private static function outbox(): OutboxInterface
    {
        $outbox = service('outbox');

        if (! $outbox instanceof OutboxInterface) {
            throw new \RuntimeException('The outbox service is not bound to a Common\\Contracts\\OutboxInterface implementation.');
        }

        return $outbox;
    }

    private static function auditWriter(): AuditWriterInterface
    {
        $audit = service('auditWriter');

        if (! $audit instanceof AuditWriterInterface) {
            throw new \RuntimeException('The auditWriter service is not bound to a Common\\Contracts\\AuditWriterInterface implementation.');
        }

        return $audit;
    }
}
