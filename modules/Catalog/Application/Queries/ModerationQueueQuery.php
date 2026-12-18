<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\Contracts\ModerationQueueQueryInterface;
use Modules\Catalog\Application\DTO\ModerationProductRow;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Enums\ProductStatus;

/**
 * Read side over the moderation queue (CAT-007: submitted + under_review +
 * suspended products awaiting moderator action). Implements the
 * ModerationQueueQueryInterface contract (module-internal admin surface now;
 * the future Admin module consumes the same seam).
 *
 * Read-only: the controller enforces the moderation permission for the
 * rendered surface; the authoritative check lives in the DecideProduct /
 * SuspendProduct / ResolveSuspension use cases (RBAC-REQ-03).
 *
 * @covers CAT-007
 */
final class ModerationQueueQuery implements ModerationQueueQueryInterface
{
    public function __construct(private readonly ProductRepositoryInterface $products)
    {
    }

    public function listQueue(PageRequest $page): PageResult
    {
        $result = $this->products->listForModeration(
            [
                ProductStatus::SUBMITTED->value,
                ProductStatus::UNDER_REVIEW->value,
                ProductStatus::SUSPENDED->value,
            ],
            $page,
        );

        $rows = array_map(
            static fn (array $row): ModerationProductRow => ModerationProductRow::fromRow($row),
            $result->items,
        );

        return new PageResult($rows, $result->page, $result->perPage, $result->total);
    }
}
