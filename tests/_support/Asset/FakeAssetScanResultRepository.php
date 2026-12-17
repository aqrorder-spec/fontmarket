<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\AssetScanResultRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetScanResult;

/**
 * In-memory fake for the asset_scan_results repository (integration lane).
 *
 * @covers STR-006
 */
final class FakeAssetScanResultRepository implements AssetScanResultRepositoryInterface
{
    /** @var list<AssetScanResult> */
    public array $records = [];

    private int $nextId = 1;

    public function insert(AssetScanResult $result): AssetScanResult
    {
        $stored = new AssetScanResult(
            $this->nextId,
            $result->assetVersionId,
            $result->scanner,
            $result->verdict,
            $result->findings,
            $result->scannedAt,
            $result->createdAt,
        );
        $this->records[] = $stored;
        $this->nextId++;

        return $stored;
    }

    public function findLatestByVersionId(int $assetVersionId): ?AssetScanResult
    {
        $latest = null;

        foreach ($this->records as $record) {
            if ($record->assetVersionId === $assetVersionId) {
                $latest = $record;
            }
        }

        return $latest;
    }

    public function hasPassedScan(int $assetVersionId): bool
    {
        $latest = $this->findLatestByVersionId($assetVersionId);

        return $latest !== null && $latest->passed();
    }
}
