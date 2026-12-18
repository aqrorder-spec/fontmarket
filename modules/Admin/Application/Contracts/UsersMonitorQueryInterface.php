<?php

declare(strict_types=1);

namespace Modules\Admin\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Admin\Application\DTO\UserMonitorRow;

/**
 * Users monitor read seam (PRD §6.14 ADM — user list for the admin users
 * surface).
 *
 * Documented read-only projection over Shield's `users` table
 * (constants-reconciled single file; Search/Cart projection precedent).
 * The CALLER gates ADMIN_USERS_MANAGE — this query performs no permission
 * math and returns any-scope rows.
 *
 * @covers ADM (users monitor query)
 */
interface UsersMonitorQueryInterface
{
    /**
     * Page of registered users, newest registration first.
     *
     * @return PageResult<UserMonitorRow>
     */
    public function list(PageRequest $page): PageResult;

    /**
     * Total number of registered users (dashboard/monitor counter).
     */
    public function count(): int;
}
