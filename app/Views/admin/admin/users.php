<?php

declare(strict_types=1);

/**
 * Admin users monitor view (PRD §6.14 ADM).
 *
 * ViewModel arrays only; every output is escaped with esc(); no queries
 * or side effects happen here. Read-only page (ADMIN_USERS_MANAGE gate is
 * the controller's job).
 *
 * The per-row "audit" link crosses into the audit viewer pre-filtered by
 * actor id (privilege-abuse review flow) — the only other surface this
 * page links to.
 *
 * @var list<array<string, mixed>>     $users      UserMonitorRow::toArray() rows
 * @var \Common\Pagination\PageRequest $page
 * @var int                           $total
 * @var int                           $totalPages
 * @var bool                          $hasPrev
 * @var bool                          $hasNext
 * @var int                           $registered
 */
?>
<h1>Users</h1>

<p>
    <?= esc(sprintf('%d registered users — page %d of %d', $registered, $page->page, $totalPages)) ?>
</p>

<?php if ($users === []): ?>
    <p>No users registered yet.</p>
<?php else: ?>
    <table>
        <thead>
            <tr>
                <th>Id</th>
                <th>Email</th>
                <th>Active</th>
                <th>Registered</th>
                <th>Audit</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $user): ?>
            <tr>
                <td><?= esc((string) $user['id']) ?></td>
                <td><?= esc((string) $user['email']) ?></td>
                <td><?= ((int) $user['active']) === 1 ? esc('active') : esc('inactive') ?></td>
                <td><?= esc((string) $user['created_at']) ?></td>
                <td>
                    <a href="<?= esc(route_to('admin-audit') . '?' . http_build_query(['actorId' => (string) $user['id']])) ?>">
                        <?= esc('view trail') ?>
                    </a>
                </td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>

<?php
// Pagination links (display-only string building).
$prev = route_to('admin-users') . '?' . http_build_query(['page' => (string) ($page->page - 1), 'perPage' => (string) $page->perPage]);
$next = route_to('admin-users') . '?' . http_build_query(['page' => (string) ($page->page + 1), 'perPage' => (string) $page->perPage]);
?>
<p>
    <?php if ($hasPrev): ?>
        <a href="<?= esc($prev) ?>">Previous</a>
    <?php endif ?>
    <?php if ($hasPrev && $hasNext): ?>
        <?= esc(' | ') ?>
    <?php endif ?>
    <?php if ($hasNext): ?>
        <a href="<?= esc($next) ?>">Next</a>
    <?php endif ?>
</p>
