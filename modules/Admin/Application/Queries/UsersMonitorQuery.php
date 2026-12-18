<?php

declare(strict_types=1);

namespace Modules\Admin\Application\Queries;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use CodeIgniter\Database\BaseConnection;
use Modules\Admin\Application\Contracts\UsersMonitorQueryInterface;
use Modules\Admin\Application\DTO\UserMonitorRow;

/**
 * Users monitor: documented read-only projection over Shield's `users`
 * table (PRD §6.14 ADM; Search/Cart projection precedent).
 *
 * PROJECTION RECONCILIATION (single file, constants-reconciled): this is
 * the ONLY class reading the users table directly. The Identity module
 * exposes `UserQueryInterface::find(int): ?UserSummary` (no list method),
 * so the monitor uses this explicit projection instead. Minimal documented
 * columns: id, email, active, created_at — the users.id type carries a
 * NEEDS_REVIEW @todo in the Identity user_profiles migration (ADR-0014);
 * if the deployed Shield schema moves email (e.g. onto auth_identities)
 * or renames a column, re-point THIS file only (see UserMonitorRow).
 *
 * Read-only: SELECT-only statement set, no writes, no SELECT *.
 * The CALLER gates ADMIN_USERS_MANAGE.
 *
 * @covers ADM (users monitor)
 */
final class UsersMonitorQuery implements UsersMonitorQueryInterface
{
    /** Explicit projection: never SELECT *. */
    private const COLUMNS = 'id, email, active, created_at';

    public function __construct(private readonly BaseConnection $db)
    {
    }

    public function list(PageRequest $page): PageResult
    {
        $rows = $this->db->table('users')
            ->select(self::COLUMNS)
            ->orderBy('id', 'DESC')
            ->limit($page->perPage, $page->offset())
            ->get()
            ->getResultArray();

        $users = array_map(
            static fn (array $row): UserMonitorRow => UserMonitorRow::fromRow($row),
            $rows,
        );

        $total = $this->count();

        /** @var PageResult<UserMonitorRow> $result */
        $result = new PageResult($users, $page->page, $page->perPage, $total);

        return $result;
    }

    public function count(): int
    {
        return (int) $this->db->table('users')->countAllResults();
    }
}
