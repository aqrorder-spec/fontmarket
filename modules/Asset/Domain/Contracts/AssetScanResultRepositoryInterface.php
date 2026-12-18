<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\Entities\AssetScanResult;

/**
 * Repository contract for the `asset_scan_results` table (PRD §10.2).
 *
 * @covers STR-006
 */
interface AssetScanResultRepositoryInterface
{
    /** Insert a recorded inspection outcome; returns the stored entity. */
    public function insert(AssetScanResult $result): AssetScanResult;

    /** Most recent inspection outcome for a version (progress surface). */
    public function findLatestByVersionId(int $assetVersionId): ?AssetScanResult;

    /**
     * STR-006 machine backing: true only when the latest inspection outcome
     * for the version is a PASS. The ProcessUploadSession use case consults
     * this before allowing validated -> ready, and tests use it to prove
     * "never ready before scan completed".
     */
    public function hasPassedScan(int $assetVersionId): bool;
}
