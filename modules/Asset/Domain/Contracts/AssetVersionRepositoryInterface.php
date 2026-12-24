<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;

/**
 * Repository contract for the `asset_versions` table (PRD §10.2).
 *
 * Version rows are APPEND-ONLY in practice: updates create new rows with
 * new object keys (STR-007) and the unique object_key constraint makes
 * overwrites impossible at the storage-coordinate level.
 *
 * @covers STR-002 STR-007
 */
interface AssetVersionRepositoryInterface
{
    /** Insert a new version row; returns the stored entity (id assigned). */
    public function insert(AssetVersion $version): AssetVersion;

    /** Update status/key/facts columns (pre-ready transitions + promotion). */
    public function update(AssetVersion $version): void;

    public function findById(int $id): ?AssetVersion;

    /** Latest (highest version_no) version of an asset, any status. */
    public function findLatestByAssetId(int $assetId): ?AssetVersion;

    /**
     * Latest version per asset for a BATCH of ids, keyed by asset_id.
     * Implementations MUST resolve with a single batched statement (ERN-1:
     * the listing path must not fan out into per-row reads).
     *
     * @param list<int> $assetIds
     * @return array<int, AssetVersion> present only for ids that have versions
     */
    public function findLatestByAssetIds(array $assetIds): array;

    /**
     * Version count per asset, keyed by asset_id, 0 for ids without rows.
     * Implementations MUST resolve with a single batched statement (ERN-1).
     *
     * @param list<int> $assetIds
     * @return array<int, int>
     */
    public function countByAssetIds(array $assetIds): array;

    /** Newest-first version history of an asset (STR-007 audit surface). */
    public function listByAssetId(int $assetId): array;

    /**
     * Ownership check through the parent asset (IDOR guard anchor for
     * version-scoped operations).
     */
    public function findByIdForOwner(int $versionId, int $ownerId): ?AssetVersion;

    /** Server-generated key uniqueness backing (collision => retry/new OpaqueId). */
    public function objectKeyExists(string $objectKey): bool;

    /**
     * Next sequential version_no for an asset's sibling rows
     * (1 for a fresh asset; max(version_no)+1 otherwise — STR-007).
     */
    public function nextVersionNumberFor(int $assetId): int;

    /**
     * AST-DC-02: compare-and-set update — the full row is written ONLY
     * while the row still carries the expected status. False = a
     * concurrent worker advanced the version row; re-read before retry.
     */
    public function updateWhenStatus(int $id, UploadStatus $expected, AssetVersion $next): bool;
}
