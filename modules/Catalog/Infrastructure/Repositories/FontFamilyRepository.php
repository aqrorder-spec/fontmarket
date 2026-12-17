<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Modules\Catalog\Domain\Contracts\FontFamilyRepositoryInterface;
use Modules\Catalog\Domain\Entities\FontFamily;
use Modules\Catalog\Infrastructure\Models\FontFamiliesModel;

/**
 * CI4 implementation of the font family repository (CAT-001).
 *
 * @covers CAT-001
 */
final class FontFamilyRepository implements FontFamilyRepositoryInterface
{
    private const PROJECTION = 'id, family_name, foundry, created_at, updated_at';

    public function __construct(private readonly FontFamiliesModel $model)
    {
    }

    public function insert(FontFamily $family): int
    {
        $this->model->insert($family->toRow());

        return (int) $this->model->getInsertID();
    }

    public function update(FontFamily $family): void
    {
        $id = $family->id ?? throw new \InvalidArgumentException('Cannot update a family without an id.');

        $this->model->update($id, $family->toRow());
    }

    public function findById(int $id): ?FontFamily
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('id', $id)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : FontFamily::fromRow($row);
    }

    public function findByProductId(int $productId): ?FontFamily
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->join('products', 'products.font_family_id = font_families.id', 'inner')
            ->where('products.id', $productId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : FontFamily::fromRow($row);
    }
}
