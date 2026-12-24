<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetVersion;
use Modules\Asset\Domain\Enums\UploadStatus;

/**
 * ERN-1 instrumentation: wraps ANY version repository (the real SQL one
 * or a fake) and counts method invocations, so tests can prove that the
 * listing path's version-read count is CONSTANT — no per-row fan-out.
 *
 * The real repository issues exactly ONE statement per method by
 * construction (see AssetVersionRepository), so "method call count" is a
 * faithful proxy for SQL statement count on that seam.
 */
final class CountingAssetVersionRepository implements AssetVersionRepositoryInterface
{
    /** @var array<string, int> method name => invocation count */
    public array $calls = [];

    public function __construct(private readonly AssetVersionRepositoryInterface $inner)
    {
    }

    public function callsOf(string $method): int
    {
        return $this->calls[$method] ?? 0;
    }

    public function reset(): void
    {
        $this->calls = [];
    }

    private function tap(string $method): void
    {
        $this->calls[$method] = ($this->calls[$method] ?? 0) + 1;
    }

    public function insert(AssetVersion $version): AssetVersion
    {
        $this->tap(__FUNCTION__);

        return $this->inner->insert($version);
    }

    public function update(AssetVersion $version): void
    {
        $this->tap(__FUNCTION__);
        $this->inner->update($version);
    }

    public function updateWhenStatus(int $id, UploadStatus $expected, AssetVersion $next): bool
    {
        $this->tap(__FUNCTION__);

        return $this->inner->updateWhenStatus($id, $expected, $next);
    }

    public function findById(int $id): ?AssetVersion
    {
        $this->tap(__FUNCTION__);

        return $this->inner->findById($id);
    }

    public function findLatestByAssetId(int $assetId): ?AssetVersion
    {
        $this->tap(__FUNCTION__);

        return $this->inner->findLatestByAssetId($assetId);
    }

    public function findLatestByAssetIds(array $assetIds): array
    {
        $this->tap(__FUNCTION__);

        return $this->inner->findLatestByAssetIds($assetIds);
    }

    public function countByAssetIds(array $assetIds): array
    {
        $this->tap(__FUNCTION__);

        return $this->inner->countByAssetIds($assetIds);
    }

    public function listByAssetId(int $assetId): array
    {
        $this->tap(__FUNCTION__);

        return $this->inner->listByAssetId($assetId);
    }

    public function findByIdForOwner(int $versionId, int $ownerId): ?AssetVersion
    {
        $this->tap(__FUNCTION__);

        return $this->inner->findByIdForOwner($versionId, $ownerId);
    }

    public function objectKeyExists(string $objectKey): bool
    {
        $this->tap(__FUNCTION__);

        return $this->inner->objectKeyExists($objectKey);
    }

    public function nextVersionNumberFor(int $assetId): int
    {
        $this->tap(__FUNCTION__);

        return $this->inner->nextVersionNumberFor($assetId);
    }
}
