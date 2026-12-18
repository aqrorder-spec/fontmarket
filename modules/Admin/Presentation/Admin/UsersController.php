<?php

declare(strict_types=1);

namespace Modules\Admin\Presentation\Admin;

use CodeIgniter\Controller;

use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use Modules\Admin\Config\Services;

/**
 * Users monitor — GET /admin/users (PRD §6.14 ADM).
 *
 * ADMIN_USERS_MANAGE-gated; read-only listing over the documented users
 * projection (UsersMonitorQuery — see its reconciliation docblock). The
 * table links each row to the audit viewer pre-filtered by that actor id
 * (privilege-abuse review flow).
 *
 * @covers ADM (users monitor)
 */
final class UsersController extends CodeIgniter\Controller
{
    public function index(): string
    {
        service('authorizer')->requirePermission(Permissions::ADMIN_USERS_MANAGE);

        $query = service('request')->getGet();

        $page = PageRequest::fromQuery($query, [], 'newest');

        $monitor = Services::usersMonitorQuery();

        $result = $monitor->list($page);

        return view('admin/admin/users', [
            'users'      => array_map(
                static fn ($row): array => $row->toArray(),
                $result->items,
            ),
            'page'       => $page,
            'total'      => $result->total,
            'totalPages' => $result->totalPages(),
            'hasPrev'    => $result->hasPrevious(),
            'hasNext'    => $result->hasNext(),
            'registered' => $monitor->count(),
        ]);
    }
}
