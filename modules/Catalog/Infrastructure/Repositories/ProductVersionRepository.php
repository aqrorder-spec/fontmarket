<?php

declare(strict_types=1);

namespace Modules\Catalog\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Common\Time\Clock;
use Modules\Catalog\Domain\Contracts\ProductVersionRepositoryInterface;
use Modules\Catalog\Domain\Entities\ProductVersion;
use Modules\Catalog\Infrastructure\Models\ProductVersionsModel;

/**
 * CI4 implementation of the product version repository (CAT-008).
 *
 * History rows are immutable: record() writes created_at from the Clock;
 * there is no update path and no soft delete.
 *
 * @covers CAT-008
 */
final class ProductVersionRepository implements ProductVersionRepositoryInterface
{
    private const PROJECTION = 'id, product_id, version, status, snapshot, change_summary, reason, changed_by, created_at';

    public function __construct(
        private readonly ProductVersionsModel $model,
        private readonly Clock $clock,
    ) {
    }

    public function record(ProductVersion $version): void
    {
        $row = $version->toRow() + ['created_at' => $this->clock->nowString()];

        // History writes bypass model timestamps (useTimestamps = false).
        $this->model->insert($row);
    }

    public function listByProduct(int $productId, PageRequest $page): PageResult
    {
        $total = $this->model->builder()
            ->where('product_id', $productId)
            ->countAllResults();

        // PM-RIDER-03 (PM3-CAT-06): the versions page's allowlisted key
        // ('id') is HONORED — id DESC; the default (version DESC, id DESC)
        // is unchanged for callers that never pass a sort.
        $sortColumn = $page->sort === 'id' ? 'id' : 'version';

        $rows = $this->model->builder()
            ->select(self::PROJECTION)
            ->where('product_id', $productId)
            ->orderBy($sortColumn, 'DESC')
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $versions = array_map(
            static fn (array $row): ProductVersion => ProductVersion::fromRow($row),
            $rows,
        );

        return new PageResult($versions, $page->page, $page->perPage, $total);
    }
}
