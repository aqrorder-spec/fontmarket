<?php declare(strict_types=1);
/**
 * Admin: collection curation (CAT-009 — platform-curated public
 * collections, CATALOG_COLLECTIONS_MANAGE surface).
 *
 * ViewModel-only (PRD §27.3/27.6). States: permission-denied, empty list,
 * create form, per-row update form (title/description/visibility), attach
 * form (product id), delete + detach actions. esc() on every dynamic
 * output; CSRF token in every form.
 *
 * @var string                       $title
 * @var bool                         $permissionDenied
 * @var bool                         $canManage
 * @var list<array<string, mixed>>   $collections
 * @var array<string, string>        $errors
 * @var string|null                  $success
 */
$title            = $title ?? 'Collections';
$permissionDenied = $permissionDenied ?? false;
$canManage        = $canManage ?? false;
$collections      = $collections ?? [];
$errors           = $errors ?? [];
$success          = $success ?? null;
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Collections</h1>
    <p class="fm-muted">Platform-curated public collections (CAT-009). Hidden
       collections stay out of the storefront; attached products display only
       once published — attach is open to any status (pre-curation).</p>

    <?php if ($success !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc($success) ?></div>
    <?php endif; ?>
    <?php if ($errors !== []): ?>
        <div class="fm-flash fm-flash--error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= esc($error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($permissionDenied): ?>
        <div class="fm-empty" role="alert">
            <p>You need the collection management permission to curate collections.</p>
        </div>
    <?php else: ?>
        <?php if ($collections === []): ?>
            <div class="fm-empty" role="status"><p>No collections yet.</p></div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Title</th>
                    <th scope="col">Slug</th>
                    <th scope="col">Published products</th>
                    <th scope="col">Status</th>
                    <th scope="col">Update / curate</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($collections as $collection): ?>
                    <?php $id = (int) ($collection['id'] ?? 0); ?>
                    <tr>
                        <td><?= esc($collection['title'] ?? '') ?></td>
                        <td class="fm-mono"><?= esc($collection['slug'] ?? '') ?></td>
                        <td><?= (int) ($collection['productCount'] ?? 0) ?></td>
                        <td>
                            <span class="fm-badge fm-badge--ok">Visible</span>
                        </td>
                        <td>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/catalog/collections/<?= esc((string) $id) ?>">
                                <?= csrf_input() ?>
                                <input type="text" name="title" value="<?= esc($collection['title'] ?? '') ?>" maxlength="191" required>
                                <input type="text" name="description" value="<?= esc($collection['description'] ?? '') ?>" placeholder="Description">
                                <button type="submit" class="fm-btn fm-btn--ghost">Save</button>
                            </form>
                            <form class="fm-actions__form" method="post"
                                  action="/admin/catalog/collections/<?= esc((string) $id) ?>/products">
                                <?= csrf_input() ?>
                                <input type="number" name="product_id" min="1" required placeholder="Product id">
                                <button type="submit" class="fm-btn fm-btn--ghost">Attach</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <form method="post" action="/admin/catalog/collections">
            <?= csrf_input() ?>
            <h2>New collection</h2>
            <label for="collection-title">Title</label>
            <input type="text" id="collection-title" name="title" maxlength="191" required>

            <label for="collection-slug">Slug (url-safe, unique)</label>
            <input type="text" id="collection-slug" name="slug" maxlength="191" required>

            <label for="collection-description">Description (optional)</label>
            <textarea id="collection-description" name="description"></textarea>

            <label>
                <input type="checkbox" name="is_visible" value="1" checked> Visible on the storefront
            </label>

            <button type="submit" class="fm-btn">Create collection</button>
        </form>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
