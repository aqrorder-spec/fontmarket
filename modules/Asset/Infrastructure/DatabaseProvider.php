<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure;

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
use Modules\Asset\Domain\Contracts\FontToolchainInterface;
use Modules\Asset\Domain\Contracts\ObjectIntentRepositoryInterface;
use Modules\Asset\Domain\Contracts\ProductAssetRepositoryInterface;
use Modules\Asset\Domain\ValueObjects\PreviewPolicy;
use Modules\Asset\Infrastructure\Adapters\Storage\StorageAdapterInterface;
use Modules\Asset\Infrastructure\Preview\Woff2SubsetToolchain;
use Modules\Asset\Infrastructure\Repositories\AssetRepository;
use Modules\Asset\Infrastructure\Repositories\AssetScanResultRepository;
use Modules\Asset\Infrastructure\Repositories\DatabaseAssetPreviewDerivativeRepository;
use Modules\Asset\Infrastructure\Repositories\DatabaseAssetCleanupJobRepository;
use Modules\Asset\Infrastructure\Repositories\DatabaseObjectIntentRepository;
use Modules\Asset\Infrastructure\Repositories\AssetUploadSessionRepository;
use Modules\Asset\Infrastructure\Repositories\AssetVersionRepository;
use Modules\Asset\Infrastructure\Repositories\ProductAssetRepository;

/**
 * Infrastructure provider for the Asset module's DB/IO-bound services:
 * models, repositories, adapters, commands, queries.
 *
 * Module Config\Services defers to lazy factories here so pre_system
 * registration stays side-effect light (ARCHITECTURE.md §2). Fresh model
 * instances per call (CI4 models are stateful; the underlying connection
 * stays shared through the default group — 'tests' under testing).
 *
 * @covers STR-001 STR-002 STR-004 STR-006 STR-008
 */
final class DatabaseProvider
{
    // ----------------------------------------------------------------
    // Adapters (seams) — delegated to the bind-aware module registry so
    // test/owner binding swaps flow into every command built here.
    // ----------------------------------------------------------------

    public static function storageAdapter(): StorageAdapterInterface
    {
        // STR-001 dev posture: local adapter (writable/, never web-served).
        // Owner deploy swaps the binding to an S3PresignedAdapterInterface
        // implementation (STR-003) — see Config\Services::storageAdapter.
        return \Modules\Asset\Config\Services::storageAdapter();
    }

    public static function assetValidator(): AssetValidatorInterface
    {
        return \Modules\Asset\Config\Services::assetValidator();
    }

    public static function assetScanner(): AssetScannerInterface
    {
        // STR-006 NEEDS_REVIEW: Noop default; bind a real AV adapter at
        // owner deploy time (see NoopAssetScanner docblock).
        return \Modules\Asset\Config\Services::assetScanner();
    }

    /**
     * STR-008 seam placeholder: until the Delivery module lands, download
     * authorization DENIES everything (fail-closed) — the seam is frozen,
     * the implementation is deliberately conservative.
     */
    public static function entitlementQuery(): EntitlementQueryInterface
    {
        return \Modules\Asset\Config\Services::entitlementQuery();
    }

    // ----------------------------------------------------------------
    // Repositories
    // ----------------------------------------------------------------

    public static function assetRepository(): AssetRepositoryInterface
    {
        return new AssetRepository(new \Modules\Asset\Infrastructure\Models\AssetsModel());
    }

    public static function assetVersionRepository(): AssetVersionRepositoryInterface
    {
        return new AssetVersionRepository(new \Modules\Asset\Infrastructure\Models\AssetVersionsModel());
    }

    public static function assetUploadSessionRepository(): AssetUploadSessionRepositoryInterface
    {
        return new AssetUploadSessionRepository(new \Modules\Asset\Infrastructure\Models\AssetUploadSessionsModel());
    }

    public static function assetScanResultRepository(): AssetScanResultRepositoryInterface
    {
        return new AssetScanResultRepository(
            new \Modules\Asset\Infrastructure\Models\AssetScanResultsModel(),
            service('clock'),
        );
    }

    public static function productAssetRepository(): ProductAssetRepositoryInterface
    {
        return new ProductAssetRepository(new \Modules\Asset\Infrastructure\Models\ProductAssetsModel());
    }

    // ----------------------------------------------------------------
    // Queries
    // ----------------------------------------------------------------

    public static function assetQuery(): AssetQuery
    {
        return new AssetQuery(
            self::assetRepository(),
            self::assetVersionRepository(),
            self::assetUploadSessionRepository(),
        );
    }

    // ----------------------------------------------------------------
    // Commands
    // ----------------------------------------------------------------

    public static function initiateUploadSession(): InitiateUploadSession
    {
        return new InitiateUploadSession(
            self::assetUploadSessionRepository(),
            service('clock'),
        );
    }

    public static function issueUploadCapability(): IssueUploadCapability
    {
        return new IssueUploadCapability(
            self::assetUploadSessionRepository(),
            self::storageAdapter(),
            service('clock'),
        );
    }

    public static function completeUploadSession(): CompleteUploadSession
    {
        return new CompleteUploadSession(
            self::assetUploadSessionRepository(),
            self::assetRepository(),
            self::assetVersionRepository(),
            self::storageAdapter(),
            self::assetValidator(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
            self::assetCleanupJobRepository(),
        );
    }

    public static function processUploadSession(): ProcessUploadSession
    {
        return new ProcessUploadSession(
            self::assetUploadSessionRepository(),
            self::assetVersionRepository(),
            self::assetRepository(),
            self::assetScanResultRepository(),
            self::assetScanner(),
            self::assetValidator(),
            self::storageAdapter(),
            service('outbox'),
            service('auditWriter'),
            service('clock'),
            self::assetCleanupJobRepository(),
            self::objectIntentRepository(),
        );
    }

    public static function purgeExpiredUploadSessions(): PurgeExpiredUploadSessions
    {
        return new PurgeExpiredUploadSessions(
            self::assetUploadSessionRepository(),
            self::storageAdapter(),
            service('auditWriter'),
            service('clock'),
            self::assetCleanupJobRepository(),
        );
    }

    /**
     * The S3-M09 (AST-S3-07) durable cleanup retry ledger — the
     * FK-free evidence table's repository (capture, retry, reconcile).
     */
    public static function assetCleanupJobRepository(): AssetCleanupJobRepositoryInterface
    {
        return new DatabaseAssetCleanupJobRepository(
            new \Modules\Asset\Infrastructure\Models\AssetCleanupJobsModel(),
            service('clock'),
        );
    }

    /**
     * The S3-M09 retry processor: due jobs -> bounded exponential
     * backoff -> done/dead (the dead-letter terminal state). S3-M12:
     * the pre-delete reference re-check rides the same production
     * wiring (a referenced object's delete is refused, never executed).
     */
    public static function processCleanupJobs(): ProcessCleanupJobs
    {
        return new ProcessCleanupJobs(
            self::assetCleanupJobRepository(),
            self::storageAdapter(),
            service('auditWriter'),
            service('clock'),
            self::assetVersionRepository(),
            self::assetPreviewDerivativeRepository(),
        );
    }

    /**
     * The S3-M12 durable object-intent ledger (the orphan-crash-window
     * capture) — the FK-free evidence table's repository.
     */
    public static function objectIntentRepository(): ObjectIntentRepositoryInterface
    {
        return new DatabaseObjectIntentRepository(
            new \Modules\Asset\Infrastructure\Models\AssetObjectIntentsModel(),
            service('clock'),
        );
    }

    /**
     * The S3-M12 orphan reconciliation: pending intents past grace ->
     * the reference re-check -> the M09 durable cleanup ledger (never a
     * referenced object; the closure sweep for the scheduled rows).
     */
    public static function reconcileObjectIntents(): ReconcileObjectIntents
    {
        return new ReconcileObjectIntents(
            self::objectIntentRepository(),
            self::assetCleanupJobRepository(),
            self::assetVersionRepository(),
            self::assetPreviewDerivativeRepository(),
            service('auditWriter'),
            service('clock'),
        );
    }

    /**
     * The S3-M09 ready-reference reconciliation: a missing object for
     * a READY row is ALERT-ONLY (never a delete, never a DB mutation).
     */
    public static function reconcileReadyReferences(): ReconcileReadyReferences
    {
        return new ReconcileReadyReferences(
            self::assetCleanupJobRepository(),
            self::assetVersionRepository(),
            self::storageAdapter(),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function requestAssetDownload(): RequestAssetDownload
    {
        return new RequestAssetDownload(
            self::assetVersionRepository(),
            self::entitlementQuery(),
            self::storageAdapter(),
            service('auditWriter'),
            service('clock'),
        );
    }

    public static function assetPreviewDerivativeRepository(): AssetPreviewDerivativeRepositoryInterface
    {
        return new DatabaseAssetPreviewDerivativeRepository(
            new \Modules\Asset\Infrastructure\Models\AssetPreviewDerivativesModel(),
            service('clock'),
        );
    }

    /**
     * The pinned toolchain seam (S3-M06): the binary comes from deploy
     * config (AssetRules::PREVIEW_TOOLCHAIN_BINARY — null in every
     * default posture: the pipeline reports preview-unavailable).
     */
    public static function woff2SubsetToolchain(): FontToolchainInterface
    {
        return new Woff2SubsetToolchain(\Modules\Asset\Config\AssetRules::PREVIEW_TOOLCHAIN_BINARY);
    }

    public static function generatePreviewDerivative(): GeneratePreviewDerivative
    {
        return new GeneratePreviewDerivative(
            self::assetPreviewDerivativeRepository(),
            self::assetVersionRepository(),
            self::storageAdapter(),
            self::woff2SubsetToolchain(),
            new PreviewPolicy(\Modules\Asset\Config\AssetRules::PREVIEW_BINARY_ENABLED),
            self::assetValidator(),
            service('auditWriter'),
            service('clock'),
            self::objectIntentRepository(),
        );
    }

    public static function attachProductAsset(): AttachProductAsset
    {
        return new AttachProductAsset(
            self::assetRepository(),
            self::assetVersionRepository(),
            self::productAssetRepository(),
            service('auditWriter'),
        );
    }
}
