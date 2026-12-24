<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Repositories;

use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;
use Modules\Asset\Infrastructure\Models\AssetVersionsModel;

/**
 * CI4 query-builder repository for asset_versions (PRD §10.2).
 *
 * Version rows are written via insert (new versions per STR-007) and
 * updated ONLY through pre-ready state transitions + the single
 * promotion rewrite (see AssetVersion::promoteKey guard).
 *
 * @covers STR-002 STR-007
 */
final class AssetVersionRepository implements AssetVersionRepositoryInterface
{
    private const PROJECTION = 'id, asset_id, version_no, object_key, status, checksum_sha256, '
        . 'size_bytes, content_type, storage_bucket, encryption, uploaded_by, created_at, updated_at';

    public function __construct(private readonly AssetVersionsModel $model)
    {
    }

    public function insert(AssetVersion $version): AssetVersion
    {
        $this->model->insert($version->toRow(), true);

        return $this->findById((int) $this->model->getInsertID())
            ?? throw new \RuntimeException('Inserted version could not be re-read.');
    }

    public function update(AssetVersion $version): void
    {
        $id = $version->id ?? throw new \InvalidArgumentException('Cannot update a version without an id.');

        $this->model->update($id, $version->toRow());
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetVersion $next): bool
    {
        // AST-DC-02 CAS: the full-row UPDATE carries the expected status in
        // the WHERE — a version raced past the expected state by a
        // concurrent worker moves NOTHING and returns false.
        $this->model->builder()
            ->where('id', $id)
            ->where('status', $expected->value)
            ->update($next->toRow());

        return $this->model->db()->affectedRows() === 1;
    }

    public function findById(int $id): ?AssetVersion
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetVersion::fromRow($row);
    }

    public function findLatestByAssetId(int $assetId): ?AssetVersion
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('asset_id', $assetId)
            ->orderBy('version_no', 'DESC')
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetVersion::fromRow($row);
    }

    /**
     * ERN-1: one batched statement for the whole page. Ordered by
     * asset_id, then version_no/id DESC, so the FIRST row seen per
     * asset_id is that asset's latest version.
     *
     * @param list<int> $assetIds
     * @return array<int, AssetVersion>
     */
    public function findLatestByAssetIds(array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }

        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->whereIn('asset_id', $assetIds)
            ->orderBy('asset_id', 'ASC')
            ->orderBy('version_no', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();

        $latest = [];

        foreach ($rows as $row) {
            $assetId = (int) $row['asset_id'];

            if (! isset($latest[$assetId])) {
                $latest[$assetId] = AssetVersion::fromRow($row);
            }
        }

        return $latest;
    }

    /**
     * ERN-1: one grouped count statement for the whole page, zero-filled
     * for requested ids without version rows.
     *
     * @param list<int> $assetIds
     * @return array<int, int>
     */
    public function countByAssetIds(array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }

        $rows = $this->model->builder()
            ->select('asset_id')
            ->selectCount('id', 'n')
            ->whereIn('asset_id', $assetIds)
            ->groupBy('asset_id')
            ->get()
            ->getResultArray();

        $counts = array_fill_keys(array_map('intval', $assetIds), 0);

        foreach ($rows as $row) {
            $counts[(int) $row['asset_id']] = (int) $row['n'];
        }

        return $counts;
    }

    public function listByAssetId(int $assetId): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('asset_id', $assetId)
            ->orderBy('version_no', 'DESC')
            ->orderBy('id', 'DESC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): AssetVersion => AssetVersion::fromRow($row),
            $rows,
        );
    }

    /**
     * Ownership-scoped read joins the parent asset row (explicit join on
     * the owned table's projection — no model relation calls).
     */
    public function findByIdForOwner(int $versionId, int $ownerId): ?AssetVersion
    {
        $row = $this->model->builder()
            ->select('asset_versions.id, asset_versions.asset_id, asset_versions.version_no, asset_versions.object_key, '
                . 'asset_versions.status, asset_versions.checksum_sha256, asset_versions.size_bytes, asset_versions.content_type, '
                . 'asset_versions.storage_bucket, asset_versions.encryption, asset_versions.uploaded_by, '
                . 'asset_versions.created_at, asset_versions.updated_at')
            ->join('assets', 'assets.id = asset_versions.asset_id', 'inner')
            ->where('asset_versions.id', $versionId)
            ->where('assets.user_id', $ownerId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetVersion::fromRow($row);
    }

    public function objectKeyExists(string $objectKey): bool
    {
        return $this->model->builder()
            ->where('object_key', $objectKey)
            ->limit(1)
            ->countAllResults() > 0;
    }

    public function nextVersionNumberFor(int $assetId): int
    {
        $row = $this->model->builder()
            ->selectMax('version_no', 'max_no')
            ->where('asset_id', $assetId)
            ->get()
            ->getRowArray();

        return ((int) ($row['max_no'] ?? 0)) + 1;
    }
}
