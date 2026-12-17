<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Modules\Catalog\Domain\Contracts\ProductLicenseOptionRepositoryInterface;
use Modules\Catalog\Domain\Entities\ProductLicenseOption;
use Modules\Catalog\Infrastructure\Models\ProductLicenseOptionsModel;

/**
 * CI4 implementation of the product license option repository (CAT-006;
 * License part 2 table product_license_options, owned by Catalog).
 *
 * replaceForProduct() rewrites the current configuration wholesale inside
 * the caller's transaction; reads are explicit projections.
 *
 * @covers CAT-006
 */
final class ProductLicenseOptionRepository implements ProductLicenseOptionRepositoryInterface
{
    private const PROJECTION = 'id, product_id, license_template_id, price_override, is_default, is_active, created_at, updated_at';

    public function __construct(private readonly ProductLicenseOptionsModel $model)
    {
    }

    public function replaceForProduct(int $productId, array $options): void
    {
        $this->model->builder()
            ->where('product_id', $productId)
            ->delete();

        if ($options === []) {
            return;
        }

        $rows = array_map(
            static fn (ProductLicenseOption $option): array => $option->toRow(),
            $options,
        );

        $this->model->insertBatch($rows);
    }

    public function listByProduct(int $productId, bool $activeOnly = false): array
    {
        $builder = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('product_id', $productId);

        if ($activeOnly) {
            $builder->where('is_active', 1);
        }

        $rows = $builder
            ->orderBy('is_default', 'DESC')
            ->orderBy('license_template_id', 'ASC')
            ->get()
            ->getResultArray();

        return array_map(
            static fn (array $row): ProductLicenseOption => ProductLicenseOption::fromRow($row),
            $rows,
        );
    }

    public function findByIdForProduct(int $productId, int $optionId): ?ProductLicenseOption
    {
        $row = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('product_id', $productId)
            ->where('id', $optionId)
            ->limit(1)
            ->get()
            ->getRowArray();

        return $row === null ? null : ProductLicenseOption::fromRow($row);
    }
}
