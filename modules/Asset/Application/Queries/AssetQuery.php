<?php

declare(strict_types=1);

namespace Modules\Asset\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Asset\Application\DTO\AssetSummary;
use Modules\Asset\Application\DTO\UploadSessionProgress;
use Modules\Asset\Domain\Contracts\AssetRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetUploadSessionRepositoryInterface;
use Modules\Asset\Domain\Contracts\AssetVersionRepositoryInterface;
use Modules\Asset\Domain\Enums\UploadStatus;

/**
 * Module-internal read service for the creator upload area (module comms
 * rule: cross-module reads would go through an Application contract — the
 * Asset module exposes none yet; PRD §8.3).
 *
 * Explicit projections only (PRD §27.2 rule 3), ViewModel-safe rows (no
 * object keys surface — they stay server-held).
 *
 * @covers STR-001 STR-002 STR-006
 */
final class AssetQuery
{
    /**
     * Sort allowlist for the creator asset listing.
     */
    private const SORT_ALLOWLIST = ['created', 'id'];

    public function __construct(
        private readonly AssetRepositoryInterface $assets,
        private readonly AssetVersionRepositoryInterface $versions,
        private readonly AssetUploadSessionRepositoryInterface $sessions,
    ) {
    }

    /**
     * Paginated asset listing for the creator area. Each row joins the
     * latest version status + version count (progress surface).
     *
     * ERN-1: the per-row `findLatestByAssetId()` + `listByAssetId()`
     * fan-out is replaced by TWO batched version reads for the whole
     * page, so the statement count is constant (2 asset page queries +
     * 2 batched version statements) and independent of page size.
     *
     * @return PageResult<AssetSummary>
     */
    public function listByOwner(int $ownerId, PageRequest $pageRequest): PageResult
    {
        $result = $this->assets->listByOwner($ownerId, $pageRequest);

        if ($result->items === []) {
            return new PageResult([], $result->page, $result->perPage, $result->total);
        }

        $assetIds = array_map(
            static fn ($asset): int => (int) $asset->id,
            $result->items,
        );

        $latestById = $this->versions->findLatestByAssetIds($assetIds);
        $countsById = $this->versions->countByAssetIds($assetIds);

        $rows = [];

        foreach ($result->items as $asset) {
            $id       = (int) $asset->id;
            $latest   = $latestById[$id] ?? null;

            $rows[] = AssetSummary::fromRow([
                'id'                 => $asset->id,
                'asset_class'        => $asset->assetClass->value,
                'kind'              => $asset->kind,
                'current_version_id' => $asset->currentVersionId,
                'latest_status'     => $latest?->status->value ?? 'initiated',
                'version_count'      => $countsById[$id] ?? 0,
                'created_at'         => $asset->createdAt,
            ]);
        }

        return new PageResult($rows, $result->page, $result->perPage, $result->total);
    }

    /**
     * Active (non-terminal) sessions for the owner — the "session progress"
     * block of the upload view.
     *
     * @return list<UploadSessionProgress>
     */
    public function activeSessions(int $ownerId): array
    {
        $sessions = $this->sessions->findActiveByUser($ownerId);

        return array_map(
            static fn ($session): UploadSessionProgress => UploadSessionProgress::fromRow($session->toArray()),
            $sessions,
        );
    }

    /**
     * Latest version rows across the owner's assets (the "version list"
     * block of the upload view; ViewModel-safe — no object keys).
     *
     * ERN-1: one batched latest-version read for the page's assets —
     * no per-row `findLatestByAssetId()` loop.
     *
     * @return list<array<string, mixed>>
     */
    public function recentVersionsByOwner(int $ownerId, int $limit = 10): array
    {
        $pageRequest = PageRequest::fromQuery(
            ['page' => 1, 'perPage' => max(1, $limit), 'sort' => 'created'],
            ['created', 'id'],
            'created',
        );

        $assets = $this->assets->listByOwner($ownerId, $pageRequest)->items;

        if ($assets === []) {
            return [];
        }

        $assetIds = array_map(
            static fn ($asset): int => (int) $asset->id,
            $assets,
        );

        $latestById = $this->versions->findLatestByAssetIds($assetIds);

        $rows = [];

        foreach ($assets as $asset) {
            $latest = $latestById[(int) $asset->id] ?? null;

            if ($latest !== null) {
                $rows[] = $latest->toArray() + ['asset_class' => $asset->assetClass->value, 'kind' => $asset->kind];
            }
        }

        return array_slice($rows, 0, $limit);
    }

    /**
     * Version history rows (ViewModel-safe) of one owned asset.
     *
     * @return list<array<string, mixed>>
     */
    public function versionHistory(int $ownerId, int $assetId): array
    {
        $asset = $this->assets->findByIdForOwner($assetId, $ownerId);

        if ($asset === null) {
            return [];
        }

        return array_map(
            static fn ($version): array => $version->toArray(),
            $this->versions->listByAssetId($assetId),
        );
    }

    /**
     * @return list<string> sort allowlist consumed by the controller
     */
    public static function sortAllowlist(): array
    {
        return self::SORT_ALLOWLIST;
    }

    /**
     * Presentation labels for the machine states (loading/empty/error
     * states in views stay presentation-only; CONVENTIONS.md views rule).
     *
     * @return array<string, string>
     */
    public static function statusLabels(): array
    {
        return [
            UploadStatus::INITIATED->value   => 'Initiated',
            UploadStatus::UPLOADING->value   => 'Uploading',
            UploadStatus::UPLOADED->value    => 'Uploaded',
            UploadStatus::QUARANTINED->value => 'In quarantine',
            UploadStatus::SCANNING->value    => 'Scanning',
            UploadStatus::VALIDATED->value   => 'Validated',
            UploadStatus::READY->value       => 'Ready',
            UploadStatus::FAILED->value      => 'Failed',
            UploadStatus::REJECTED->value     => 'Rejected',
        ];
    }
}
