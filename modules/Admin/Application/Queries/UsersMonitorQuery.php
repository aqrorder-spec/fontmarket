<?php

declare(strict_types=1);

namespace Modules\Admin\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Admin\Application\Contracts\UsersMonitorQueryInterface;
use Modules\Admin\Application\DTO\UserMonitorRow;
use Modules\Admin\Domain\Contracts\UsersMonitorReadInterface;

/**
 * Users monitor: read-only orchestration over the documented users
 * projection (PRD §6.14 ADM; Search/Cart projection precedent).
 *
 * ERN-5 (external audit P1-2 class closure): the Application query issues
 * NO SQL of its own — the users-table read lives in the Infrastructure
 * read repository (DatabaseUsersMonitorRead) behind the Domain contract
 * UsersMonitorReadInterface. Row shaping only happens here
 * (UserMonitorRow::fromRow).
 *
 * Read-only: the CALLER gates ADMIN_USERS_MANAGE.
 *
 * @covers ADM (users monitor)
 */
final class UsersMonitorQuery implements UsersMonitorQueryInterface
{
    public function __construct(private readonly UsersMonitorReadInterface $read)
    {
    }

    public function list(PageRequest $page): PageResult
    {
        $users = array_map(
            static fn (array $row): UserMonitorRow => UserMonitorRow::fromRow($row),
            $this->read->listRows($page),
        );

        $total = $this->read->count();

        /** @var PageResult<UserMonitorRow> $result */
        $result = new PageResult($users, $page->page, $page->perPage, $total);

        return $result;
    }

    public function count(): int
    {
        return $this->read->count();
    }
}
