<?php declare(strict_types=1);
/**
 * Admin: product moderation queue + decision forms (CAT-007).
 *
 * ViewModel-only (PRD §27.3/27.6): capability flags (canDecide/canSuspend)
 * and row arrays from the controller; no permission resolution, no queries
 * here. esc() on every dynamic output. States: permission-denied, empty
 * queue, per-status action forms with reason inputs.
 *
 * @var string $title
 * @var bool $permissionDenied
 * @var bool $canDecide
 * @var bool $canSuspend
 * @var list<array<string, mixed>> $products
 * @var array<string, int|bool>|null $pagination
 * @var array<string, string> $errors
 * @var string|null $success
 */
$title            = $title ?? 'Product moderation';
$permissionDenied = $permissionDenied ?? false;
$canDecide        = $canDecide ?? false;
$canSuspend       = $canSuspend ?? false;
$products         = $products ?? [];
$pagination       = $pagination ?? null;
$errors           = $errors ?? [];
$success          = $success ?? null;
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Product moderation</h1>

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
            <p class="fm-muted">You need moderation permissions (moderation.products.decide
               or moderation.products.suspend) to view the queue.</p>
        </div>
    <?php elseif ($products === []): ?>
        <div class="fm-empty" role="status">
            <p>No products waiting for moderation right now.</p>
        </div>
    <?php else: ?>
        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">Product</th>
                <th scope="col">Creator</th>
                <th scope="col">Status</th>
                <th scope="col">Version</th>
                <th scope="col">Updated</th>
                <th scope="col">Decisions</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($products as $product): ?>
                <?php
                $id     = (int) ($product['id'] ?? 0);
                $status = (string) ($product['status'] ?? '');
                ?>
                <tr>
                    <td>
                        <strong><?= esc($product['display_name'] ?? '') ?></strong><br>
                        <span class="fm-muted"><?= esc($product['family_name'] ?? '') ?></span><br>
                        <span class="fm-mono">/catalog/products/<?= esc($product['slug'] ?? '') ?></span>
                    </td>
                    <td class="fm-mono">user#<?= esc((string) ($product['creator_id'] ?? 0)) ?></td>
                    <td>
                        <span class="fm-badge<?= $status === 'suspended' ? ' fm-badge--warn' : '' ?>">
                            <?= esc($product['status_label'] ?? $status) ?>
                        </span>
                    </td>
                    <td class="fm-mono">v<?= esc((string) ($product['version'] ?? 1)) ?></td>
                    <td><?= esc($product['updated_at'] ?? '—') ?></td>
                    <td class="fm-actions">
                        <?php if ($status === 'submitted' && $canDecide): ?>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/moderation/products/<?= esc((string) $id) ?>/pickup">
                                <?= csrf_input() ?>
                                <input type="text" name="note" placeholder="Optional note" maxlength="255">
                                <button type="submit" class="fm-btn fm-btn--ghost">Pick up</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($status === 'under_review' && $canDecide): ?>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/moderation/products/<?= esc((string) $id) ?>/approve">
                                <?= csrf_input() ?>
                                <input type="text" name="note" placeholder="Optional note" maxlength="255">
                                <button type="submit" class="fm-btn">Approve</button>
                            </form>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/moderation/products/<?= esc((string) $id) ?>/reject">
                                <?= csrf_input() ?>
                                <input type="text" name="reason" placeholder="Reason (required)" maxlength="255" required>
                                <button type="submit" class="fm-btn fm-btn--danger">Reject</button>
                            </form>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/moderation/products/<?= esc((string) $id) ?>/request-changes">
                                <?= csrf_input() ?>
                                <input type="text" name="reason" placeholder="Reason (required)" maxlength="255" required>
                                <button type="submit" class="fm-btn fm-btn--ghost">Request changes</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($status === 'published' && $canSuspend): ?>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/moderation/products/<?= esc((string) $id) ?>/suspend">
                                <?= csrf_input() ?>
                                <input type="text" name="reason" placeholder="Reason (required)" maxlength="255" required>
                                <button type="submit" class="fm-btn fm-btn--danger">Suspend</button>
                            </form>
                        <?php endif; ?>

                        <?php if ($status === 'suspended' && $canSuspend): ?>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/moderation/products/<?= esc((string) $id) ?>/resolve">
                                <?= csrf_input() ?>
                                <input type="hidden" name="target" value="published">
                                <input type="text" name="reason" placeholder="Reason (required)" maxlength="255" required>
                                <button type="submit" class="fm-btn">Restore</button>
                            </form>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/moderation/products/<?= esc((string) $id) ?>/resolve">
                                <?= csrf_input() ?>
                                <input type="hidden" name="target" value="under_review">
                                <input type="text" name="reason" placeholder="Reason (required)" maxlength="255" required>
                                <button type="submit" class="fm-btn fm-btn--ghost">Back to review</button>
                            </form>
                        <?php endif; ?>

                        <a class="fm-btn fm-btn--ghost"
                           href="/admin/catalog/products/<?= esc((string) $id) ?>/versions">History</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($pagination !== null): ?>
            <nav class="fm-pagination" aria-label="Moderation queue pagination">
                <?php if ((bool) ($pagination['hasPrevious'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost" href="/admin/moderation/products?page=<?= esc((string) max(1, (int) ($pagination['page'] ?? 1) - 1)) ?>">Previous</a>
                <?php endif; ?>
                <span class="fm-muted">
                    Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?>
                    (<?= esc((string) ($pagination['total'] ?? 0)) ?> products)
                </span>
                <?php if ((bool) ($pagination['hasNext'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost" href="/admin/moderation/products?page=<?= esc((string) ((int) ($pagination['page'] ?? 1) + 1)) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
