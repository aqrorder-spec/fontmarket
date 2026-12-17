<?php declare(strict_types=1);
/**
 * Creator: own product listing (CAT-001: every status visible to the
 * owner; drafts never public). ViewModel-only (PRD §27.3/27.6); esc() on
 * every dynamic output; states: empty, flash notice/error, per-status
 * action affordances (capability flags come from the controller as data:
 * the status machine labels are presentation-only).
 *
 * @var string $title
 * @var list<array<string, mixed>> $products
 * @var array<string, int|bool> $pagination
 * @var array<string, string> $errors
 * @var string|null $success
 */
$title      = $title ?? 'Your products';
$products   = $products ?? [];
$pagination = $pagination ?? [];
$errors     = $errors ?? [];
$success    = $success ?? null;

$statusLabels = [
    'draft'             => 'Draft',
    'submitted'         => 'Submitted',
    'under_review'      => 'Under review',
    'changes_requested' => 'Changes requested',
    'approved'          => 'Approved',
    'published'         => 'Published',
    'suspended'         => 'Suspended',
    'rejected'          => 'Rejected',
    'archived'          => 'Archived',
];
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-creator-products">
    <header class="fm-creator-products__header">
        <h1>Your products</h1>
        <a class="fm-btn" href="/creator/products/new">New font family product</a>
    </header>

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

    <?php if ($products === []): ?>
        <div class="fm-empty" role="status">
            <p>No products yet — create your first font family draft above.</p>
        </div>
    <?php else: ?>
        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">Product</th>
                <th scope="col">Status</th>
                <th scope="col">Version</th>
                <th scope="col">Price</th>
                <th scope="col">Updated</th>
                <th scope="col">Actions</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($products as $product): ?>
                <?php
                $status = (string) ($product['status'] ?? '');
                $id     = (int) ($product['id'] ?? 0);
                ?>
                <tr>
                    <td>
                        <strong><?= esc($product['display_name'] ?? '') ?></strong><br>
                        <span class="fm-muted"><?= esc($product['family_name'] ?? '') ?></span>
                    </td>
                    <td>
                        <span class="fm-badge<?= $status === 'published' ? ' fm-badge--ok' : '' ?>">
                            <?= esc($statusLabels[$status] ?? $status) ?>
                        </span>
                    </td>
                    <td class="fm-mono">v<?= esc((string) ($product['version'] ?? 1)) ?></td>
                    <td class="fm-money">
                        <?php if (isset($product['price_amount_minor']) && $product['price_amount_minor'] !== null): ?>
                            <?= esc(number_format(((int) $product['price_amount_minor']) / 100, 2)) ?> <?= esc($product['currency'] ?? '') ?>
                        <?php else: ?>
                            <span class="fm-muted">Not set</span>
                        <?php endif; ?>
                    </td>
                    <td><?= esc($product['updated_at'] ?? '—') ?></td>
                    <td class="fm-actions">
                        <a class="fm-btn fm-btn--ghost" href="/creator/products/<?= esc((string) $id) ?>/edit">Edit</a>

                        <?php if ($status === 'draft' || $status === 'changes_requested'): ?>
                            <form class="fm-actions__form" method="post" action="/creator/products/<?= esc((string) $id) ?>/submit">
                                <?= csrf_input() ?>
                                <button type="submit" class="fm-btn">Submit for review</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($status === 'approved'): ?>
                            <form class="fm-actions__form" method="post" action="/creator/products/<?= esc((string) $id) ?>/publish">
                                <?= csrf_input() ?>
                                <button type="submit" class="fm-btn">Publish</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($status === 'published'): ?>
                            <form class="fm-actions__form" method="post" action="/creator/products/<?= esc((string) $id) ?>/archive">
                                <?= csrf_input() ?>
                                <button type="submit" class="fm-btn fm-btn--danger">Archive</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <nav class="fm-pagination" aria-label="Products pagination">
            <?php if ((bool) ($pagination['hasPrevious'] ?? false)): ?>
                <a class="fm-btn fm-btn--ghost" href="/creator/products?page=<?= esc((string) max(1, (int) ($pagination['page'] ?? 1) - 1)) ?>">Previous</a>
            <?php endif; ?>
            <span class="fm-muted">
                Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?>
                (<?= esc((string) ($pagination['total'] ?? 0)) ?> products)
            </span>
            <?php if ((bool) ($pagination['hasNext'] ?? false)): ?>
                <a class="fm-btn fm-btn--ghost" href="/creator/products?page=<?= esc((string) ((int) ($pagination['page'] ?? 1) + 1)) ?>">Next</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
