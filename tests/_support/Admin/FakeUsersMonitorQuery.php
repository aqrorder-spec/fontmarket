<?php

declare(strict_types=1);

namespace Tests\Support\Admin;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Admin\Application\Contracts\UsersMonitorQueryInterface;
use Modules\Admin\Application\DTO\UserMonitorRow;

/**
 * PM-RIDER-01 (PM-AUD-05 §5.7): the users-tile fake — the dashboard's
 * users monitor seam for the assembleTiles unit lane (the house fake
 * pattern: id/email/active/created_at only, no hashes, no tokens, no IPs).
 */
final class FakeUsersMonitorQuery implements UsersMonitorQueryInterface
{
    /** @var list<UserMonitorRow> */
    public array $rows;

    public function __construct(int $howMany = 7)
    {
        $this->rows = array_map(
            static fn (int $i): UserMonitorRow => new UserMonitorRow(
                $i,
                sprintf('fake-user-%d@example.test', $i),
                1,
                '2026-12-30 09:00:00',
            ),
            range(1, max(1, $howMany)),
        );
    }

    public function list(PageRequest $page): PageResult
    {
        $offset = ($page->page - 1) * $page->perPage;

        return new PageResult(
            array_slice($this->rows, $offset, $page->perPage),
            $page->page,
            $page->perPage,
            count($this->rows),
        );
    }

    public function count(): int
    {
        return count($this->rows);
    }
}
