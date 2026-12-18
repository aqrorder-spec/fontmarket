<?php

declare(strict_types=1);

/**
 * Admin audit viewer view (PRD §6.14 ADM; ADR-0012).
 *
 * ViewModel arrays only; every output is escaped with esc(); no queries
 * or side effects happen here. Read-only page: the filter form is a plain
 * GET form — no CSRF token (csrf guards state-changing requests only).
 *
 * `context` cells arrive as array (intact JSON), string (truncated
 * prefix / legacy text) or null — all three render safely.
 *
 * @var list<array<string, mixed>>                    $entries    AuditLogEntry::toArray() rows
 * @var \Common\Pagination\PageRequest                $page
 * @var int                                           $total
 * @var int                                           $totalPages
 * @var bool                                          $hasPrev
 * @var bool                                          $hasNext
 * @var array{action: string, actorId: string, targetType: string, since: string} $form
 */
?>
<h1>Audit trail</h1>

<form method="get" action="<?= esc(route_to('admin-audit')) ?>">
    <label>
        Action
        <input type="text" name="action" value="<?= esc($form['action']) ?>" maxlength="191">
    </label>
    <label>
        Actor id
        <input type="number" name="actorId" min="1" value="<?= esc($form['actorId']) ?>">
    </label>
    <label>
        Target type
        <input type="text" name="targetType" value="<?= esc($form['targetType']) ?>" maxlength="64">
    </label>
    <label>
        Since
        <input type="date" name="since" value="<?= esc($form['since']) ?>">
    </label>
    <button type="submit">Filter</button>
</form>

<p>
    <?= esc(sprintf('%d matching entries — page %d of %d', $total, $page->page, $totalPages)) ?>
</p>

<?php if ($entries === []): ?>
    <p>No audit entries match the current filters.</p>
<?php else: ?>
    <table>
        <thead>
            <tr>
                <th>Occurred</th>
                <th>Actor</th>
                <th>Groups</th>
                <th>Action</th>
                <th>Target</th>
                <th>Context</th>
                <th>Correlation</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($entries as $entry): ?>
            <tr>
                <td><?= esc((string) $entry['occurred_at']) ?></td>
                <td><?= $entry['actor_id'] === null ? esc('guest') : esc((string) $entry['actor_id']) ?></td>
                <td><?= esc(implode(', ', $entry['actor_groups'])) ?></td>
                <td><?= esc((string) $entry['action']) ?></td>
                <td><?= esc((string) $entry['target_type'] . ($entry['target_id'] !== null && $entry['target_id'] !== '' ? ' #' . (string) $entry['target_id'] : '')) ?></td>
                <td>
                    <?php if ($entry['context'] === null): ?>
                        <?= esc('—') ?>
                    <?php elseif (is_array($entry['context'])): ?>
                        <?= esc((string) json_encode($entry['context'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>
                    <?php else: ?>
                        <?= esc((string) $entry['context']) ?>
                    <?php endif ?>
                </td>
                <td><?= $entry['correlation_id'] === null ? esc('—') : esc((string) $entry['correlation_id']) ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
<?php endif ?>

<?php
// Pagination links carry the filter state forward (display-only string building).
$keep = [
    'perPage'    => (string) $page->perPage,
    'action'     => $form['action'],
    'actorId'    => $form['actorId'],
    'targetType' => $form['targetType'],
    'since'      => $form['since'],
];
$prev = route_to('admin-audit') . '?' . http_build_query(array_merge($keep, ['page' => (string) ($page->page - 1)]));
$next = route_to('admin-audit') . '?' . http_build_query(array_merge($keep, ['page' => (string) ($page->page + 1)]));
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
