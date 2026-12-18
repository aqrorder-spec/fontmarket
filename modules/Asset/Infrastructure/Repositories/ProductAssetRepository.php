<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Repositories;

use Modules\Asset\Domain\Contracts\ProductAssetRepositoryInterface;
use Modules\Asset\Domain\Entities\ProductAsset;
use Modules\Asset\Infrastructure\Models\ProductAssetsModel;

/**
 * CI4 query-builder repository for product_assets (PRD §10.2).
 *
 * @covers STR-007
 */
final class ProductAssetRepository implements ProductAssetRepositoryInterface
{
    private const PROJECTION = 'id, product_id, asset_id, asset_version_id, role, created_at';

    public function __construct(private readonly ProductAssetsModel $model)
    {
    }

    public function insert(ProductAsset $link): ProductAsset
    {
        $this->model->insert($link->toRow(), true);

        return $this->findById((int) $this->model->getInsertID())
            ?? throw new \RuntimeException('Inserted product link could not be re-read.');
    }

    public function exists(int $productId, int $assetId, string $role): bool
    {
        return $this->model->builder()
            ->where('product_id', $productId)
            ->where('asset_id', $assetId)
            ->where('role', $role)
            ->limit(1)
            ->countAllResults() > 0;
    }

    public function listByProductId(int $productId): array
    {
        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('product_id', $productId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): ProductAsset => ProductAsset::fromRow($row),
            $rows,
        );
    }

    private function findById(int $id): ?ProductAsset
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : ProductAsset::fromRow($row);
    }
}
