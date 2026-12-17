<?php declare(strict_types=1);
/**
 * Admin: product version history (CAT-008 change trace).
 *
 * ViewModel-only (PRD §27.3/27.6). States: permission-denied, empty
 * history, snapshot rows newest first. The reason column carries the
 * moderator/creator-supplied reason recorded with state transitions
 * (PRD §6.3 note).
 *
 * @var string $title
 * @var bool $permissionDenied
 * @var int $productId
 * @var list<array<string, mixed>> $versions
 * @var array<string, int|bool>|null $pagination
 * @var array<string, string> $errors
 * @var string|null $success
 */
$title            = $title ?? 'Product versions';
$permissionDenied = $permissionDenied ?? false;
$productId        = $productId ?? 0;
$versions         = $versions ?? [];
$pagination       = $pagination ?? null;
$errors           = $errors ?? [];
$success          = $success ?? null;
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Product #<?= esc((string) $productId) ?> — version history</h1>

    <?php if ($success !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc($success) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="fm-flash fm-flash--error" role="alert">
            <ul>
                <?php foreach ($errors as $key => $message): ?>
                    <li><?= esc($key) ?>: <?= esc($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($permissionDenied): ?>
        <div class="fm-empty" role="alert">
            <h2 class="fm-admin__denied">Permission denied</h2>
            <p class="fm-muted">You need moderation permissions to read product history.</p>
        </div>
    <?php elseif ($versions === []): ?>
        <div class="fm-empty" role="status">
            <p>No version rows recorded for this product yet.</p>
        </div>
    <?php else: ?>
        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">Version</th>
                <th scope="col">Status</th>
                <th scope="col">Change</th>
                <th scope="col">Reason</th>
                <th scope="col">Actor</th>
                <th scope="col">Recorded at</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($versions as $version): ?>
                <tr>
                    <td class="fm-mono">v<?= esc((string) ($version['version'] ?? 1)) ?></td>
                    <td><span class="fm-badge"><?= esc($version['status'] ?? '') ?></span></td>
                    <td><?= esc($version['change_summary'] ?? '') ?></td>
                    <td><?= esc($version['reason'] ?? '—') ?></td>
                    <td class="fm-mono">
                        <?= ($version['changed_by'] ?? null) !== null ? 'user#' . esc((string) $version['changed_by']) : '—' ?>
                    </td>
                    <td><?= esc($version['created_at'] ?? '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($pagination !== null): ?>
            <nav class="fm-pagination" aria-label="Version history pagination">
                <?php if ((bool) ($pagination['hasPrevious'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost"
                       href="/admin/catalog/products/<?= esc((string) $productId) ?>/versions?page=<?= esc((string) max(1, (int) ($pagination['page'] ?? 1) - 1)) ?>">Previous</a>
                <?php endif; ?>
                <span class="fm-muted">
                    Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?>
                    (<?= esc((string) ($pagination['total'] ?? 0)) ?> versions)
                </span>
                <?php if ((bool) ($pagination['hasNext'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost"
                       href="/admin/catalog/products/<?= esc((string) $productId) ?>/versions?page=<?= esc((string) ((int) ($pagination['page'] ?? 1) + 1)) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>

    <p><a class="fm-btn fm-btn--ghost" href="/admin/moderation/products">Back to moderation</a></p>
</div>
<?= $this->endSection() ?>
