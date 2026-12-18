<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Asset\Domain\Contracts\AssetRepositoryInterface;
use Modules\Asset\Domain\Entities\Asset;

/**
 * In-memory fake for the assets repository (integration lane: the upload
 * lifecycle test drives the real commands without a database).
 *
 * @covers STR-001 STR-007
 */
final class FakeAssetRepository implements AssetRepositoryInterface
{
    /** @var array<int, Asset> */
    public array $rows = [];

    private int $nextId = 1;

    public function insert(Asset $asset): Asset
    {
        $stored = new Asset(
            $this->nextId,
            $asset->ownerId,
            $asset->assetClass,
            $asset->kind,
            $asset->currentVersionId,
            $asset->createdAt,
            $asset->updatedAt,
        );
        $this->rows[$this->nextId] = $stored;
        $this->nextId++;

        return $stored;
    }

    public function update(Asset $asset): void
    {
        $id = $asset->id ?? throw new \InvalidArgumentException('Cannot update without an id.');
        $this->rows[$id] = $asset;
    }

    public function findById(int $id): ?Asset
    {
        return $this->rows[$id] ?? null;
    }

    public function findByIdForOwner(int $id, int $ownerId): ?Asset
    {
        $asset = $this->rows[$id] ?? null;

        return $asset !== null && $asset->ownerId === $ownerId ? $asset : null;
    }

    public function listByOwner(int $ownerId, PageRequest $pageRequest): PageResult
    {
        $owned = array_values(array_filter(
            $this->rows,
            static fn (Asset $asset): bool => $asset->ownerId === $ownerId,
        ));

        $total = count($owned);
        $slice = array_slice($owned, $pageRequest->offset(), $pageRequest->perPage);

        return new PageResult($slice, $pageRequest->page, $pageRequest->perPage, $total);
    }
}
