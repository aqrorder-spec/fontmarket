<?php declare(strict_types=1);
/**
 * Admin: license templates listing (LIC-001).
 *
 * ViewModel-only (PRD §27.3/27.6): the controller passed capability flags
 * and row arrays; no queries, no permission resolution, no SQL here.
 * esc() on every dynamic output.
 *
 * @var string $title
 * @var bool   $canManageLicenses
 * @var bool   $permissionDenied
 * @var string|null $notice
 * @var string|null $noticeError
 * @var list<array<string, mixed>> $templates
 * @var bool   $scopeAll
 * @var array<string, int|bool> $pagination
 */
$title             = $title ?? 'License templates';
$canManageLicenses = $canManageLicenses ?? false;
$permissionDenied  = $permissionDenied ?? false;
$notice            = $notice ?? null;
$noticeError       = $noticeError ?? null;
$templates         = $templates ?? [];
$scopeAll          = $scopeAll ?? false;
$pagination        = $pagination ?? [];
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>License templates</h1>

    <?php if ($notice !== null): ?>
        <div class="fm-flash fm-flash--success" role="status"><?= esc($notice) ?></div>
    <?php endif; ?>
    <?php if ($noticeError !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc($noticeError) ?></div>
    <?php endif; ?>

    <?php if ($permissionDenied): ?>
        <div class="fm-empty" role="alert">
            <h2 class="fm-admin__denied">Permission denied</h2>
            <p class="fm-muted">You do not have permission to manage platform license templates.</p>
        </div>
    <?php else: ?>
        <div class="fm-admin__toolbar">
            <?php if ($scopeAll): ?>
                <a class="fm-btn fm-btn--ghost" href="/admin/licenses">Show active only</a>
            <?php else: ?>
                <a class="fm-btn fm-btn--ghost" href="/admin/licenses?scope=all">Show all (incl. deactivated)</a>
            <?php endif; ?>
            <?php if ($canManageLicenses): ?>
                <a class="fm-btn fm-btn--primary" href="/admin/licenses/create">New template</a>
            <?php endif; ?>
        </div>

        <?php if ($templates === []): ?>
            <div class="fm-empty" role="status">
                <p>No license templates yet (DEC-013: license taxonomy is TBD —
                templates are created by admins after Product Owner ratification).</p>
            </div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Slug</th>
                    <th scope="col">Usage limits</th>
                    <th scope="col">Status</th>
                    <th scope="col">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($templates as $template): ?>
                    <tr>
                        <td><?= esc($template['name'] ?? '') ?></td>
                        <td><code><?= esc($template['slug'] ?? '') ?></code></td>
                        <td>
                            <?php if (($template['usage_limits'] ?? []) === []): ?>
                                <span class="fm-muted">Not set</span>
                            <?php else: ?>
                                <?php foreach (($template['usage_limits'] ?? []) as $limit): ?>
                                    <span class="fm-badge">
                                        <?= esc($limit['kind']) ?>: <?= esc((string) $limit['limit']) ?>
                                    </span>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((bool) ($template['is_active'] ?? false)): ?>
                                <span class="fm-badge fm-badge--ok">Active</span>
                            <?php else: ?>
                                <span class="fm-badge fm-badge--muted">Deactivated</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($canManageLicenses): ?>
                                <a class="fm-btn fm-btn--ghost" href="/admin/licenses/<?= esc((string) ($template['id'] ?? 0)) ?>/edit">Edit</a>
                                <?php if ((bool) ($template['is_active'] ?? false)): ?>
                                    <form class="fm-inline" method="post" action="/admin/licenses/<?= esc((string) ($template['id'] ?? 0)) ?>/deactivate">
                                        <?= csrf_input() ?>
                                        <button type="submit" class="fm-btn fm-btn--danger">Deactivate</button>
                                    </form>
                                <?php endif; ?>
                            <?php else: ?>
                                <span class="fm-muted" aria-hidden="true">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <nav class="fm-pagination" aria-label="Templates pagination">
                <?php if ((bool) ($pagination['hasPrevious'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost" href="/admin/licenses<?= $scopeAll ? '?scope=all&amp;' : '?' ?>page=<?= esc((string) max(1, (int) ($pagination['page'] ?? 1) - 1)) ?>">Previous</a>
                <?php endif; ?>
                <span class="fm-muted">Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?> (<?= esc((string) ($pagination['total'] ?? 0)) ?> templates)</span>
                <?php if ((bool) ($pagination['hasNext'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost" href="/admin/licenses<?= $scopeAll ? '?scope=all&amp;' : '?' ?>page=<?= esc((string) ((int) ($pagination['page'] ?? 1) + 1)) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
