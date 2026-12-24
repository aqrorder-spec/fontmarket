<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;

/**
 * In-memory fake for the asset_versions repository (integration lane).
 *
 * Ownership-scoped reads resolve through the asset_id => owner map the
 * fixture builder supplies via withAssetOwners().
 *
 * @covers STR-002 STR-007
 */
final class FakeAssetVersionRepository implements AssetVersionRepositoryInterface
{
    /** @var array<int, AssetVersion> */
    public array $rows = [];

    /**
     * @var array<int, int> asset_id => owner user_id
     */
    public array $assetOwnersById = [];

    private int $nextId = 1;

    /**
     * @param array<int, int> $owners asset_id => user_id
     */
    public function withAssetOwners(array $owners): self
    {
        $this->assetOwnersById = $owners;

        return $this;
    }

    public function insert(AssetVersion $version): AssetVersion
    {
        $stored = new AssetVersion(
            $this->nextId,
            $version->assetId,
            $version->versionNo,
            $version->objectKey,
            $version->status,
            $version->checksumSha256,
            $version->sizeBytes,
            $version->contentType,
            $version->storageBucket,
            $version->encryption,
            $version->uploadedBy,
            $version->createdAt,
            $version->updatedAt,
        );
        $this->rows[$this->nextId] = $stored;
        $this->nextId++;

        return $stored;
    }

    public function update(AssetVersion $version): void
    {
        $id = $version->id ?? throw new \InvalidArgumentException('Cannot update without an id.');
        $this->rows[$id] = $version;
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetVersion $next): bool
    {
        $current = $this->rows[$id] ?? null;

        if ($current === null || $current->status !== $expected) {
            return false; // CAS lost: row vanished or moved concurrently.
        }

        $this->rows[$id] = $next;

        return true;
    }

    public function findById(int $id): ?AssetVersion
    {
        return $this->rows[$id] ?? null;
    }

    public function findLatestByAssetId(int $assetId): ?AssetVersion
    {
        $latest = null;

        foreach ($this->rows as $version) {
            if ($version->assetId === $assetId) {
                if ($latest === null || $version->versionNo > $latest->versionNo) {
                    $latest = $version;
                }
            }
        }

        return $latest;
    }

    public function findLatestByAssetIds(array $assetIds): array
    {
        $latest = [];

        foreach ($assetIds as $assetId) {
            $version = $this->findLatestByAssetId((int) $assetId);

            if ($version !== null) {
                $latest[(int) $assetId] = $version;
            }
        }

        return $latest;
    }

    public function countByAssetIds(array $assetIds): array
    {
        $counts = [];

        foreach ($assetIds as $assetId) {
            $counts[(int) $assetId] = count($this->listByAssetId((int) $assetId));
        }

        return $counts;
    }

    public function listByAssetId(int $assetId): array
    {
        $versions = array_values(array_filter(
            $this->rows,
            static fn (AssetVersion $version): bool => $version->assetId === $assetId,
        ));

        usort($versions, static fn (AssetVersion $a, AssetVersion $b): int => $b->versionNo <=> $a->versionNo);

        return $versions;
    }

    public function findByIdForOwner(int $versionId, int $ownerId): ?AssetVersion
    {
        $version = $this->rows[$versionId] ?? null;

        if ($version === null) {
            return null;
        }

        return isset($this->assetOwnersById[$version->assetId])
            && $this->assetOwnersById[$version->assetId] === $ownerId
            ? $version
            : null;
    }

    public function objectKeyExists(string $objectKey): bool
    {
        foreach ($this->rows as $version) {
            if ($version->objectKey->value === $objectKey) {
                return true;
            }
        }

        return false;
    }

    public function nextVersionNumberFor(int $assetId): int
    {
        $max = 0;

        foreach ($this->rows as $version) {
            if ($version->assetId === $assetId && $version->versionNo > $max) {
                $max = $version->versionNo;
            }
        }

        return $max + 1;
    }
}
