<?php

declare(strict_types=1);

namespace Modules\Admin\Infrastructure\Repositories;

use Common\Pagination\PageRequest;
use Modules\Admin\Domain\Contracts\UsersMonitorReadInterface;

/**
 * CI4 query-builder implementation of the users-monitor read (ADM; ERN-5:
 * SQL in Infrastructure, Application orchestrates only).
 *
 * Read-only: SELECT-only statement set, no writes, no SELECT * (explicit
 * projection). The CALLER gates ADMIN_USERS_MANAGE — Presentation, never
 * this repository.
 *
 * @covers ADM (users monitor projection SQL)
 */
final class DatabaseUsersMonitorRead implements UsersMonitorReadInterface
{
    /** Explicit projection: never SELECT *. */
    private const COLUMNS = 'id, email, active, created_at';

    public function listRows(PageRequest $page): array
    {
        return db()->table('users')
            ->select(self::COLUMNS)
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();
    }

    public function count(): int
    {
        return (int) db()->table('users')->countAllResults();
    }
}
