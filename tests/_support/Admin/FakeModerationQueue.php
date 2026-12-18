<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Catalog\Application\Contracts\ModerationQueueQueryInterface;

/**
 * Canned ModerationQueueQuery for the dashboard tile unit test — only
 * listQueue() is consumed by DashboardController::assembleTiles(), and
 * only its ->total (the queue-count tile is an aggregate).
 */
final class FakeModerationQueue implements ModerationQueueQueryInterface
{
    /** Products awaiting moderator action surfaced on the dashboard tile. */
    public int $total = 3;

    public function listQueue(PageRequest $page): PageResult
    {
        return new PageResult([], $page->page, $page->perPage, $this->total);
    }
}
