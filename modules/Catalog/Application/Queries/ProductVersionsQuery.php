<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\DTO\ProductVersionRow;
use Modules\Catalog\Domain\Contracts\ProductVersionRepositoryInterface;

/**
 * Read side over the product version history (CAT-008 change trace).
 * Module-internal query powering the admin versions view; rows are
 * immutable snapshots written by the command side.
 *
 * Read-only; the controller enforces the surface permission.
 *
 * @covers CAT-008
 */
final class ProductVersionsQuery
{
    public function __construct(private readonly ProductVersionRepositoryInterface $versions)
    {
    }

    /**
     * @return PageResult<ProductVersionRow>
     */
    public function listForProduct(int $productId, PageRequest $page): PageResult
    {
        $result = $this->versions->listByProduct($productId, $page);

        $rows = array_map(
            static fn ($version): ProductVersionRow => $version instanceof \Modules\Catalog\Domain\Entities\ProductVersion
                ? ProductVersionRow::fromRow($version->toArray())
                : ProductVersionRow::fromRow((array) $version),
            $result->items,
        );

        return new PageResult($rows, $result->page, $result->perPage, $result->total);
    }
}
