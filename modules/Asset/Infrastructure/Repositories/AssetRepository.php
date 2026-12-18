<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Asset\Domain\Contracts\AssetRepositoryInterface;
use Modules\Asset\Domain\Entities\Asset;
use Modules\Asset\Infrastructure\Models\AssetsModel;

/**
 * CI4 query-builder repository for assets (PRD §10.2).
 *
 * Reads use explicit column projections (PRD §27.2 rule 3) with bounded
 * pagination and a deterministic id tie-breaker. Writes go through the
 * model's allowed-field protection + timestamps.
 *
 * @covers STR-001 STR-007
 */
final class AssetRepository implements AssetRepositoryInterface
{
    private const PROJECTION = 'id, user_id, asset_class, kind, current_version_id, created_at, updated_at';

    private const SORT_COLUMNS = [
        'created' => 'created_at',
        'id'      => 'id',
    ];

    public function __construct(private readonly AssetsModel $model)
    {
    }

    public function insert(Asset $asset): Asset
    {
        $this->model->insert($asset->toRow(), true);

        return $this->findById((int) $this->model->getInsertID())
            ?? throw new \RuntimeException('Inserted asset could not be re-read.');
    }

    public function update(Asset $asset): void
    {
        $id = $asset->id ?? throw new \InvalidArgumentException('Cannot update an asset without an id.');

        $this->model->update($id, $asset->toRow());
    }

    public function findById(int $id): ?Asset
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Asset::fromRow($row);
    }

    public function findByIdForOwner(int $id, int $ownerId): ?Asset
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->where('user_id', $ownerId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : Asset::fromRow($row);
    }

    public function listByOwner(int $ownerId, PageRequest $pageRequest): PageResult
    {
        $column = self::SORT_COLUMNS[$pageRequest->sort] ?? null;

        if ($column === null) {
            throw new \InvalidArgumentException(sprintf('Sort "%s" is not allowed.', $pageRequest->sort));
        }

        $total = $this->model->builder()
            ->where('user_id', $ownerId)
            ->countAllResults();

        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('user_id', $ownerId)
            ->orderBy($column, 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($pageRequest->perPage, $pageRequest->offset())
            ->get()
            ->getResultArray();

        $items = array_map(
            static fn (array $row): Asset => Asset::fromRow($row),
            $rows,
        );

        return new PageResult($items, $pageRequest->page, $pageRequest->perPage, $total);
    }
}
