<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;

/**
 * Scripted Asset version reads for the Delivery unit lane (STR-008):
 * findById resolves from the scripted map; every other method is a
 * minimal null/empty stub (Delivery only consumes findById on the
 * download path).
 */
final class FakeAssetVersionRepository implements AssetVersionRepositoryInterface
{
    /** @var array<int, AssetVersion> */
    private array $versions = [];

    /**
     * @param list<AssetVersion> $versions
     */
    public function __construct(array $versions = [])
    {
        foreach ($versions as $version) {
            $this->add($version);
        }
    }

    public function add(AssetVersion $version): void
    {
        if ($version->id !== null) {
            $this->versions[$version->id] = $version;
        }
    }

    public function insert(AssetVersion $version): AssetVersion
    {
        return $version;
    }

    public function update(AssetVersion $version): void
    {
        // No-op stub (not consumed by the Delivery lane).
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetVersion $next): bool
    {
        return false; // No-op stub (not consumed by the Delivery lane).
    }

    public function findById(int $id): ?AssetVersion
    {
        return $this->versions[$id] ?? null;
    }

    public function findLatestByAssetId(int $assetId): ?AssetVersion
    {
        return null;
    }

    public function findLatestByAssetIds(array $assetIds): array
    {
        return [];
    }

    public function countByAssetIds(array $assetIds): array
    {
        return array_fill_keys(array_map('intval', $assetIds), 0);
    }

    public function listByAssetId(int $assetId): array
    {
        return [];
    }

    public function findByIdForOwner(int $versionId, int $ownerId): ?AssetVersion
    {
        return null;
    }

    public function objectKeyExists(string $objectKey): bool
    {
        return false;
    }

    public function nextVersionNumberFor(int $assetId): int
    {
        return 1;
    }
}
