<?php declare(strict_types=1);
/**
 * Admin: catalog taxonomy management (CAT-003 — categories & tags CRUD,
 * CATALOG_TAXONOMY_MANAGE surface).
 *
 * ViewModel-only (PRD §27.3/27.6). States: permission-denied, empty lists,
 * create forms, per-row update forms (name + active toggle — rows are
 * never deleted). esc() on every dynamic output; CSRF token in every form.
 *
 * @var string $title
 * @var bool $permissionDenied
 * @var bool $canManage
 * @var list<array<string, mixed>> $categories
 * @var list<array<string, mixed>> $tags
 * @var array<string, string> $errors
 * @var string|null $success
 */
$title            = $title ?? 'Catalog taxonomy';
$permissionDenied = $permissionDenied ?? false;
$canManage        = $canManage ?? false;
$categories       = $categories ?? [];
$tags             = $tags ?? [];
$errors           = $errors ?? [];
$success          = $success ?? null;
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Catalog taxonomy</h1>
    <p class="fm-muted">Categories and tags are filter values (CAT-003). Deactivating a
       value keeps existing mappings intact but removes it from filters and new assignments.</p>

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
            <p class="fm-muted">You need catalog.taxonomy.manage to view this page.</p>
        </div>
    <?php else: ?>

        <!-- Categories -->
        <section aria-labelledby="categories-heading">
            <h2 id="categories-heading">Categories</h2>
            <?php if ($categories === []): ?>
                <div class="fm-empty" role="status"><p>No categories yet.</p></div>
            <?php else: ?>
                <table class="fm-table">
                    <thead>
                    <tr>
                        <th scope="col">Name</th>
                        <th scope="col">Slug</th>
                        <th scope="col">Status</th>
                        <th scope="col">Update</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($categories as $category): ?>
                        <?php $id = (int) ($category['id'] ?? 0); ?>
                        <tr>
                            <td><?= esc($category['name'] ?? '') ?></td>
                            <td class="fm-mono"><?= esc($category['slug'] ?? '') ?></td>
                            <td>
                                <?php if ((bool) ($category['is_active'] ?? false)): ?>
                                    <span class="fm-badge fm-badge--ok">Active</span>
                                <?php else: ?>
                                    <span class="fm-badge fm-badge--muted">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form class="fm-actions__form" method="post"
                                      action="/admin/catalog/taxonomy/categories/<?= esc((string) $id) ?>">
                                    <?= csrf_input() ?>
                                    <input type="text" name="name" value="<?= esc($category['name'] ?? '') ?>" maxlength="191" required>
                                    <label>
                                        <input type="checkbox" name="is_active" value="1"
                                            <?= (bool) ($category['is_active'] ?? false) ? 'checked' : '' ?>>
                                        Active
                                    </label>
                                    <button type="submit" class="fm-btn fm-btn--ghost">Save</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <form method="post" action="/admin/catalog/taxonomy/categories">
                <?= csrf_input() ?>
                <h3>New category</h3>
                <label for="category-name">Name</label>
                <input type="text" id="category-name" name="name" maxlength="191" required>

                <label for="category-slug">Slug (url-safe, unique)</label>
                <input type="text" id="category-slug" name="slug" maxlength="191" required>

                <label>
                    <input type="checkbox" name="is_active" value="1" checked> Active
                </label>

                <button type="submit" class="fm-btn">Create category</button>
            </form>
        </section>

        <!-- Tags -->
        <section aria-labelledby="tags-heading">
            <h2 id="tags-heading">Tags</h2>
            <?php if ($tags === []): ?>
                <div class="fm-empty" role="status"><p>No tags yet.</p></div>
            <?php else: ?>
                <table class="fm-table">
                    <thead>
                    <tr>
                        <th scope="col">Name</th>
                        <th scope="col">Slug</th>
                        <th scope="col">Status</th>
                        <th scope="col">Update</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($tags as $tag): ?>
                        <?php $id = (int) ($tag['id'] ?? 0); ?>
                        <tr>
                            <td><?= esc($tag['name'] ?? '') ?></td>
                            <td class="fm-mono"><?= esc($tag['slug'] ?? '') ?></td>
                            <td>
                                <?php if ((bool) ($tag['is_active'] ?? false)): ?>
                                    <span class="fm-badge fm-badge--ok">Active</span>
                                <?php else: ?>
                                    <span class="fm-badge fm-badge--muted">Inactive</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <form class="fm-actions__form" method="post"
                                      action="/admin/catalog/taxonomy/tags/<?= esc((string) $id) ?>">
                                    <?= csrf_input() ?>
                                    <input type="text" name="name" value="<?= esc($tag['name'] ?? '') ?>" maxlength="191" required>
                                    <label>
                                        <input type="checkbox" name="is_active" value="1"
                                            <?= (bool) ($tag['is_active'] ?? false) ? 'checked' : '' ?>>
                                        Active
                                    </label>
                                    <button type="submit" class="fm-btn fm-btn--ghost">Save</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>

            <form method="post" action="/admin/catalog/taxonomy/tags">
                <?= csrf_input() ?>
                <h3>New tag</h3>
                <label for="tag-name">Name</label>
                <input type="text" id="tag-name" name="name" maxlength="191" required>

                <label for="tag-slug">Slug (url-safe, unique)</label>
                <input type="text" id="tag-slug" name="slug" maxlength="191" required>

                <label>
                    <input type="checkbox" name="is_active" value="1" checked> Active
                </label>

                <button type="submit" class="fm-btn">Create tag</button>
            </form>
        </section>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
