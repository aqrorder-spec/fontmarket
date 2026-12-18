<?php

declare(strict_types=1);

namespace Modules\Catalog\Domain\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Domain\Entities\ProductVersion;

/**
 * Product version history persistence contract (CAT-008: snapshot rows for
 * product changes; history rows are immutable — insert + read only).
 *
 * Implementations: Modules\Catalog\Infrastructure\Repositories\ProductVersionRepository.
 */
interface ProductVersionRepositoryInterface
{
    /** Append one immutable snapshot row (inside the caller's transaction). */
    public function record(ProductVersion $version): void;

    /**
     * Version history for one product, newest first.
     *
     * @return PageResult<ProductVersion>
     */
    public function listByProduct(int $productId, PageRequest $page): PageResult;
}
