<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Repositories;

use Common\Time\Clock;
use Modules\Asset\Domain\Contracts\AssetScanResultRepositoryInterface;
use Modules\Asset\Domain\Entities\AssetScanResult;
use Modules\Asset\Domain\Enums\ScanVerdict;
use Modules\Asset\Infrastructure\Models\AssetScanResultsModel;

/**
 * CI4 query-builder repository for asset_scan_results (PRD §10.2).
 *
 * Evidence rows are append-only: insert() stamps created_at itself
 * (the model has no auto-timestamps on this table).
 *
 * @covers STR-006
 */
final class AssetScanResultRepository implements AssetScanResultRepositoryInterface
{
    private const PROJECTION = 'id, asset_version_id, scanner, verdict, findings, scanned_at, created_at';

    public function __construct(
        private readonly AssetScanResultsModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function insert(AssetScanResult $result): AssetScanResult
    {
        $row = $result->toRow();
        $row['created_at'] = $this->clock->nowString();

        $this->model->insert($row, true);

        return $this->findLatestByVersionId($result->assetVersionId)
            ?? throw new \RuntimeException('Inserted scan result could not be re-read.');
    }

    public function findLatestByVersionId(int $assetVersionId): ?AssetScanResult
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('asset_version_id', $assetVersionId)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : AssetScanResult::fromRow($row);
    }

    public function hasPassedScan(int $assetVersionId): bool
    {
        $row = $this->model->builder()
            ->select('verdict')
            ->where('asset_version_id', $assetVersionId)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row !== null && (string) $row['verdict'] === ScanVerdict::PASSED->value;
    }
}
