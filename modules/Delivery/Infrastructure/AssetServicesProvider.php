<?php

declare(strict_types=1);

namespace Modules\Delivery\Infrastructure;

use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;

/**
 * Asset seam resolver for Delivery (STR-008): one guarded bridge to the
 * Asset module's version reads + storage adapter, registered as the
 * services `assetVersionRepository` + `storageAdapter` under
 * Modules\Asset\Config\Services — mirrors License's OrderSnapshotProvider
 * (the class_exists guard is here because modules merge in waves and the
 * dependency may be absent at bootstrap time).
 *
 * PHP-level coupling is exactly this file: everything else in Delivery
 * consumes the interfaces only.
 *
 * @covers STR-008
 */
final class AssetServicesProvider
{
    /** Asset module services registrar. */
    private const ASSET_SERVICES = 'Modules\\Asset\\Config\\Services';

    public static function assetVersionRepository(): AssetVersionRepositoryInterface
    {
        self::assertAssetServicesRegistered();

        /** @var AssetVersionRepositoryInterface $versions */
        $versions = \Modules\Asset\Config\Services::assetVersionRepository();

        return $versions;
    }

    public static function storageAdapter(): StorageAdapterInterface
    {
        self::assertAssetServicesRegistered();

        /** @var StorageAdapterInterface $storage */
        $storage = \Modules\Asset\Config\Services::storageAdapter();

        return $storage;
    }

    /**
     * True when the Asset module's services registrar is installed.
     */
    public static function assetModuleInstalled(): bool
    {
        return class_exists(self::ASSET_SERVICES)
            && method_exists(self::ASSET_SERVICES, 'assetVersionRepository')
            && method_exists(self::ASSET_SERVICES, 'storageAdapter');
    }

    /**
     * Fail loud on resolution (pre-system wiring mistakes), never silently.
     */
    private static function assertAssetServicesRegistered(): void
    {
        if (! self::assetModuleInstalled()) {
            throw new \RuntimeException(
                'Asset module not available: Modules\\Asset\\Config\\Services::assetVersionRepository()/'
                . 'storageAdapter() are not registered; Delivery delivery (STR-008) resolves object keys '
                . 'and streams bytes through the Asset module. Install/merge modules/Asset before '
                . 'enabling Delivery flows.',
            );
        }
    }
}
