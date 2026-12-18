<?php declare(strict_types=1);
/**
 * Buyer purchase library list (LIC-004). ViewModel-only data:
 * $title, $items (entitlement summaries), $pagination, optional
 * $permissionDenied / $notFound state flags. esc() on every dynamic
 * output; money and status labels are presentation-only here — every
 * capability decision was made in the controller boundary (RBAC-REQ-02).
 *
 * @var string $title
 * @var list<array<string, mixed>> $items
 * @var array<string, int|bool> $pagination
 * @var bool $permissionDenied
 * @var bool $notFound
 */
$title            = $title ?? 'Your purchase library';
$items            = $items ?? [];
$pagination       = $pagination ?? [];
$permissionDenied = $permissionDenied ?? false;
$notFound         = $notFound ?? false;

$statusLabels = [
    'active'  => 'Active',
    'revoked' => 'Revoked',
];
?>
<?= $this->extend('layouts/public') ?>
<?= $this->section('content') ?>
<section class="fm-library">
    <header class="fm-library__header">
        <h1>Your purchase library</h1>
        <p class="fm-muted">Licenses you purchased — their terms are frozen at purchase time.</p>
    </header>

    <?php if ($permissionDenied): ?>
        <div class="fm-flash fm-flash--error" role="alert">
            <p>Permission denied — this area requires the buyer library permission.</p>
        </div>
    <?php elseif ($notFound): ?>
        <div class="fm-flash fm-flash--error" role="alert">
            <p>That license was not found in your library.</p>
        </div>
    <?php elseif ($items === []): ?>
        <div class="fm-empty" role="status">
            <p>No licenses yet — purchases you complete will appear here.</p>
        </div>
    <?php else: ?>
        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">Product</th>
                <th scope="col">Order</th>
                <th scope="col">Status</th>
                <th scope="col">Granted</th>
                <th scope="col">Actions</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $item): ?>
                <?php
                $status = (string) ($item['status'] ?? '');
                $id     = (int) ($item['id'] ?? 0);
                ?>
                <tr>
                    <td>
                        <strong><?= esc($item['product_display_name'] ?? '') ?></strong><br>
                        <span class="fm-muted"><?= esc($item['product_slug'] ?? '') ?></span>
                    </td>
                    <td class="fm-mono"><?= esc($item['order_number'] ?? '') ?></td>
                    <td>
                        <span class="fm-badge<?= $status === 'active' ? ' fm-badge--ok' : '' ?>">
                            <?= esc($statusLabels[$status] ?? $status) ?>
                        </span>
                    </td>
                    <td><?= esc($item['granted_at'] ?? '—') ?></td>
                    <td class="fm-actions">
                        <a class="fm-btn fm-btn--ghost" href="<?= esc(route_to('library-detail', $id)) ?>">Details</a>
                        <a class="fm-btn fm-btn--ghost" href="<?= esc(route_to('library-receipt', $id)) ?>">Receipt</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <nav class="fm-pagination" aria-label="Library pagination">
            <?php if ((bool) ($pagination['hasPrevious'] ?? false)): ?>
                <a class="fm-btn fm-btn--ghost"
                   href="/account/library?page=<?= esc((string) max(1, (int) ($pagination['page'] ?? 1) - 1)) ?>">Previous</a>
            <?php endif; ?>
            <span class="fm-muted">
                Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?>
                (<?= esc((string) ($pagination['total'] ?? 0)) ?> licenses)
            </span>
            <?php if ((bool) ($pagination['hasNext'] ?? false)): ?>
                <a class="fm-btn fm-btn--ghost"
                   href="/account/library?page=<?= esc((string) ((int) ($pagination['page'] ?? 1) + 1)) ?>">Next</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
