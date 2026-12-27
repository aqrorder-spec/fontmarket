<?php

declare(strict_types=1);

namespace Modules\Asset\Config;

use Modules\Asset\Application\Commands\AttachProductAsset;
use Modules\Asset\Application\Commands\CompleteUploadSession;
use Modules\Asset\Application\Commands\GeneratePreviewDerivative;
use Modules\Asset\Application\Commands\InitiateUploadSession;
use Modules\Asset\Application\Commands\IssueUploadCapability;
use Modules\Asset\Application\Commands\ProcessCleanupJobs;
use Modules\Asset\Application\Commands\ProcessUploadSession;
use Modules\Asset\Application\Commands\PurgeExpiredUploadSessions;
use Modules\Asset\Application\Commands\ReconcileObjectIntents;
use Modules\Asset\Application\Commands\ReconcileReadyReferences;
use Modules\Asset\Application\Commands\RequestAssetDownload;
use Modules\Asset\Application\Contracts\EntitlementQueryInterface;
use Modules\Asset\Application\Queries\AssetQuery;
use Modules\Asset\Domain\Contracts\AssetCleanupJobRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetPreviewDerivativeRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetScanResultRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetValidatorInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Contracts\ObjectIntentRepositoryInterface;
use Modules\Asset\Domain\Contracts\ProductAssetRepositoryInterface;
use Modules\Asset\Infrastructure\Adapters\Scanning\NoopAssetScanner;
use Modules\Asset\Infrastructure\Adapters\Storage\LocalFilesystemAdapter;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Asset\Infrastructure\Adapters\Validation\BasicAssetValidator;
use Modules\Asset\Infrastructure\DatabaseProvider;
use Modules\Asset\Infrastructure\Services\NullEntitlementQuery;

/**
 * Asset module service registry (BaseService-style, module-local).
 *
 * register() is invoked once at pre_system by app/Config\Services::
 * registerModules() and may only share services through this registry —
 * no route side effects, no eager connections, no event subscriptions
 * (the Asset module has no inbound subscriptions; it only EMITS
 * asset.uploaded / asset.validation_passed through the shared outbox).
 *
 * Adapter bindings (storage/validator/scanner/entitlements) are swappable
 * seams — tests and owner deployments bind alternatives without code
 * changes (STR-003/STR-006/STR-008 plug points).
 *
 * @covers STR-002 STR-003 STR-004 STR-006 STR-008
 */
final class Services
{
    /**
     * Adapter/interface bindings (interface => concrete). Test seam:
     * bind() swaps before resolving services.
     *
     * @var array<class-string, class-string>
     */
    private static array $bindings = [
        StorageAdapterInterface::class            => LocalFilesystemAdapter::class,
        AssetValidatorInterface::class             => BasicAssetValidator::class,
        AssetScannerInterface::class               => NoopAssetScanner::class,
        EntitlementQueryInterface::class           => NullEntitlementQuery::class,
    ];

    /**
     * Shared instances keyed by factory method name.
     *
     * @var array<string, object>
     */
    private static array $instances = [];

    /**
     * Module registration entry point (app/Config\Services::registerModules()):
     * re-asserts default bindings — now ENV-AWARE (ADR-0022/ADR-0023:
     * asset.storageAdapter=s3 / asset.scanner=clamd select the real
     * adapters) — no side effects on the event dispatcher, no
     * outbox/audit rebinding (cross-module contracts are owned by
     * Notification/Admin).
     */
    public static function register(): void
    {
        self::$bindings = [
            StorageAdapterInterface::class  => AdapterSelection::storageAdapterClass(),
            AssetValidatorInterface::class   => BasicAssetValidator::class,
            AssetScannerInterface::class    => AdapterSelection::scannerClass(),
            EntitlementQueryInterface::class => NullEntitlementQuery::class,
        ];
    }

    /** Swap an adapter binding (test seam / owner deploy seam). */
    public static function bind(string $interface, string $concrete): void
    {
        self::$bindings[$interface] = $concrete;
    }

    /**
     * Current bound concrete for a swappable seam (guard introspection —
     * ERN-6 ProductionPostureGuard reads the bindings without resolving
     * the adapters); null for unknown interfaces.
     */
    public static function binding(string $interface): ?string
    {
        return self::$bindings[$interface] ?? null;
    }

    /** Clear shared instances (test seam — cross-test leakage guard). */
    public static function reset(): void
    {
        self::$instances = [];
    }

    // ------------------------------------------------------------------
    // Adapter seams (bind-aware: bound classes must be constructible
    // without arguments; production defaults come from DatabaseProvider)
    // ------------------------------------------------------------------

    public static function storageAdapter(bool $getShared = true): StorageAdapterInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): StorageAdapterInterface {
            return self::construct(self::$bindings[StorageAdapterInterface::class]);
        });
    }

    public static function assetValidator(bool $getShared = true): AssetValidatorInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): AssetValidatorInterface {
            $class = self::$bindings[AssetValidatorInterface::class];

            return new $class();
        });
    }

    public static function assetScanner(bool $getShared = true): AssetScannerInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): AssetScannerInterface {
            return self::construct(self::$bindings[AssetScannerInterface::class]);
        });
    }

    /**
     * STR-008 seam (frozen interface): the Delivery module rebinds this
     * to its entitlement-backed implementation when it lands.
     */
    public static function entitlementQuery(bool $getShared = true): EntitlementQueryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static function (): EntitlementQueryInterface {
            $class = self::$bindings[EntitlementQueryInterface::class];

            return new $class();
        });
    }

    // ------------------------------------------------------------------
    // Repositories
    // ------------------------------------------------------------------

    public static function assetRepository(bool $getShared = true): AssetRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): AssetRepositoryInterface
            => DatabaseProvider::assetRepository());
    }

    public static function assetVersionRepository(bool $getShared = true): AssetVersionRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): AssetVersionRepositoryInterface
            => DatabaseProvider::assetVersionRepository());
    }

    public static function assetUploadSessionRepository(bool $getShared = true): AssetUploadSessionRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): AssetUploadSessionRepositoryInterface
            => DatabaseProvider::assetUploadSessionRepository());
    }

    public static function assetScanResultRepository(bool $getShared = true): AssetScanResultRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): AssetScanResultRepositoryInterface
            => DatabaseProvider::assetScanResultRepository());
    }

    public static function productAssetRepository(bool $getShared = true): ProductAssetRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): ProductAssetRepositoryInterface
            => DatabaseProvider::productAssetRepository());
    }

    // ------------------------------------------------------------------
    // Query service
    // ------------------------------------------------------------------

    public static function assetQuery(bool $getShared = true): AssetQuery
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): AssetQuery
            => DatabaseProvider::assetQuery());
    }

    // ------------------------------------------------------------------
    // Use cases (commands)
    // ------------------------------------------------------------------

    public static function initiateUploadSession(bool $getShared = true): InitiateUploadSession
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): InitiateUploadSession
            => DatabaseProvider::initiateUploadSession());
    }

    public static function issueUploadCapability(bool $getShared = true): IssueUploadCapability
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): IssueUploadCapability
            => DatabaseProvider::issueUploadCapability());
    }

    public static function completeUploadSession(bool $getShared = true): CompleteUploadSession
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): CompleteUploadSession
            => DatabaseProvider::completeUploadSession());
    }

    public static function processUploadSession(bool $getShared = true): ProcessUploadSession
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): ProcessUploadSession
            => DatabaseProvider::processUploadSession());
    }

    public static function purgeExpiredUploadSessions(bool $getShared = true): PurgeExpiredUploadSessions
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): PurgeExpiredUploadSessions
            => DatabaseProvider::purgeExpiredUploadSessions());
    }

    public static function assetPreviewDerivativeRepository(bool $getShared = true): AssetPreviewDerivativeRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): AssetPreviewDerivativeRepositoryInterface
            => DatabaseProvider::assetPreviewDerivativeRepository());
    }

    public static function generatePreviewDerivative(bool $getShared = true): GeneratePreviewDerivative
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): GeneratePreviewDerivative
            => DatabaseProvider::generatePreviewDerivative());
    }

    public static function assetCleanupJobRepository(bool $getShared = true): AssetCleanupJobRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): AssetCleanupJobRepositoryInterface
            => DatabaseProvider::assetCleanupJobRepository());
    }

    public static function processCleanupJobs(bool $getShared = true): ProcessCleanupJobs
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): ProcessCleanupJobs
            => DatabaseProvider::processCleanupJobs());
    }

    public static function reconcileReadyReferences(bool $getShared = true): ReconcileReadyReferences
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): ReconcileReadyReferences
            => DatabaseProvider::reconcileReadyReferences());
    }

    public static function objectIntentRepository(bool $getShared = true): ObjectIntentRepositoryInterface
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): ObjectIntentRepositoryInterface
            => DatabaseProvider::objectIntentRepository());
    }

    public static function reconcileObjectIntents(bool $getShared = true): ReconcileObjectIntents
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): ReconcileObjectIntents
            => DatabaseProvider::reconcileObjectIntents());
    }

    public static function attachProductAsset(bool $getShared = true): AttachProductAsset
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): AttachProductAsset
            => DatabaseProvider::attachProductAsset());
    }

    public static function requestAssetDownload(bool $getShared = true): RequestAssetDownload
    {
        return self::shared(__FUNCTION__, $getShared, static fn (): RequestAssetDownload
            => DatabaseProvider::requestAssetDownload());
    }

    // ------------------------------------------------------------------

    /**
     * @template T of object
     *
     * @param callable(): T $factory
     *
     * @return T
     */
    private static function shared(string $key, bool $getShared, callable $factory): object
    {
        if (! $getShared) {
            return $factory();
        }

        return self::$instances[$key] ??= $factory();
    }

    /**
     * Adapter construction protocol: env-configured real adapters expose
     * fromEnvironment() (fail-closed on missing mandatory values); the
     * dev-default adapters keep their no-arg constructors.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function construct(string $class): object
    {
        if (method_exists($class, 'fromEnvironment')) {
            return $class::fromEnvironment();
        }

        return new $class();
    }
}
