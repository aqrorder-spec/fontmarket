<?php declare(strict_types=1);
/**
 * Creator area: asset listing (STR-004/STR-006/STR-007).
 *
 * ViewModel-only (PRD §27.3/27.6): the controller passed ViewModel rows and
 * capability state; no queries, no permission resolution, no object keys
 * (storage coordinates stay server-held) here. esc() on every dynamic
 * output. States rendered: success/error flash, permission-denied,
 * empty, table.
 *
 * @var string $title
 * @var bool   $permissionDenied
 * @var string|null $success
 * @var list<array<string, mixed>> $errors
 * @var list<array<string, mixed>> $assets
 * @var array<string, int|bool> $pagination
 */
$title            = $title ?? 'Your assets';
$permissionDenied = $permissionDenied ?? false;
$success          = $success ?? null;
$errors           = $errors ?? [];
$assets           = $assets ?? [];
$pagination       = $pagination ?? [];
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-section">
    <h1>Your assets</h1>
    <p class="fm-muted">Master files, previews, and their upload state. Files only become usable after inspection.</p>

    <?php if ($success !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc($success) ?></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="fm-alert fm-alert--error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= esc((string) $error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($permissionDenied): ?>
        <div class="fm-empty" role="alert">
            <h2 class="fm-empty__title">Permission denied</h2>
            <p class="fm-muted">You need the creator upload permission (assets.upload) to manage assets.</p>
        </div>
    <?php else: ?>
        <div class="fm-admin__toolbar">
            <a class="fm-btn fm-btn--primary" href="/creator/assets/upload">Upload a new asset</a>
        </div>

        <?php if ($assets === []): ?>
            <div class="fm-empty" role="status">
                <p>No assets yet. Uploaded files appear here with their inspection state.</p>
            </div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Asset</th>
                    <th scope="col">Class</th>
                    <th scope="col">Kind</th>
                    <th scope="col">Versions</th>
                    <th scope="col">Latest state</th>
                    <th scope="col">Current version</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($assets as $asset): ?>
                    <tr>
                        <td>#<?= esc((string) ($asset['id'] ?? 0)) ?></td>
                        <td><span class="fm-badge"><?= esc((string) ($asset['asset_class'] ?? '')) ?></span></td>
                        <td><?= esc((string) ($asset['kind'] ?? '')) ?></td>
                        <td><?= esc((string) ($asset['version_count'] ?? 0)) ?></td>
                        <td>
                            <?php $status = (string) ($asset['latest_status'] ?? ''); ?>
                            <?php if ($status === 'ready'): ?>
                                <span class="fm-badge fm-badge--ok"><?= esc((string) ($asset['status_label'] ?? $status)) ?></span>
                            <?php elseif (in_array($status, ['failed', 'rejected'], true)): ?>
                                <span class="fm-badge fm-badge--danger"><?= esc((string) ($asset['status_label'] ?? $status)) ?></span>
                            <?php else: ?>
                                <span class="fm-badge fm-badge--muted"><?= esc((string) ($asset['status_label'] ?? $status)) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (($asset['current_version_id'] ?? null) !== null): ?>
                                v<?= esc((string) ($asset['current_version_id'] ?? '')) ?>
                            <?php else: ?>
                                <span class="fm-muted" aria-hidden="true">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <nav class="fm-pagination" aria-label="Assets pagination">
                <?php if ((bool) ($pagination['hasPrevious'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost" href="/creator/assets?page=<?= esc((string) max(1, (int) ($pagination['page'] ?? 1) - 1)) ?>">Previous</a>
                <?php endif; ?>
                <span class="fm-muted">Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?> (<?= esc((string) ($pagination['total'] ?? 0)) ?> assets)</span>
                <?php if ((bool) ($pagination['hasNext'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost" href="/creator/assets?page=<?= esc((string) ((int) ($pagination['page'] ?? 1) + 1)) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
