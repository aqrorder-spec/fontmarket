<?php declare(strict_types=1);
/**
 * Admin: article management (D05-BUILD-02 — content.articles.manage
 * surface, admin only).
 *
 * ViewModel-only (PRD §27.3/27.6). States: load error, empty list,
 * create form, per-row edit form (title/body/seo — slug immutable),
 * publish (optional scheduled published_at) / unpublish actions,
 * pagination. esc() on every dynamic output; CSRF token in every form.
 *
 * @var string                     $title
 * @var list<array<string, mixed>> $rows
 * @var int                        $total
 * @var int                        $page
 * @var int                        $pageSize
 * @var string|null                $error
 */
$title   = $title ?? 'Content — articles';
$rows    = $rows ?? [];
$total   = $total ?? 0;
$page    = $page ?? 1;
$pageSize = $pageSize ?? 20;
$error   = $error ?? null;

$pages = (int) ceil($total / $pageSize);
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Content — articles</h1>
    <p class="fm-muted">Articles publish through the deterministic gate
       (published_at &le; now). A future-dated publication moment schedules
       the article — it stays invisible until its own time. The stored body
       is always the sanitizer's output.</p>

    <?php if (session('message') !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>
    <?php if (session('error') !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc($error) ?></div>
    <?php endif; ?>

    <section class="fm-admin__section">
        <h2>Create article</h2>
        <form method="post" action="<?= esc(route_to('admin-content-articles-store')) ?>">
            <?= csrf_field() ?>
            <p><label for="new-slug">Slug</label><br>
                <input type="text" id="new-slug" name="slug" maxlength="191" required
                       placeholder="lowercase-with-hyphens"></p>
            <p><label for="new-title">Title</label><br>
                <input type="text" id="new-title" name="title" maxlength="191" required></p>
            <p><label for="new-body">Body (HTML — sanitized at write)</label><br>
                <textarea id="new-body" name="body_html" rows="8" cols="80" required></textarea></p>
            <p><label for="new-seo">SEO meta (optional JSON: {"title":…,"description":…})</label><br>
                <textarea id="new-seo" name="seo_meta" rows="3" cols="80"></textarea></p>
            <p><button type="submit" class="fm-btn fm-btn--primary">Create article</button></p>
        </form>
    </section>

    <section class="fm-admin__section">
        <h2>Existing articles (<?= (int) $total ?>)</h2>
        <?php if ($rows === []): ?>
            <div class="fm-empty" role="status"><p>No articles yet.</p></div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Title</th>
                    <th scope="col">Slug</th>
                    <th scope="col">Status</th>
                    <th scope="col">Published at</th>
                    <th scope="col">Updated</th>
                    <th scope="col">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $id     = (int) ($row['id'] ?? 0);
                    $status = (string) ($row['status'] ?? 'draft');
                    $badge  = $status === 'published' ? 'fm-badge--ok' : ($status === 'draft' ? 'fm-badge--muted' : 'fm-badge--warn');
                    ?>
                    <tr>
                        <td><strong><?= esc($row['title'] ?? '') ?></strong></td>
                        <td class="fm-mono"><?= esc($row['slug'] ?? '') ?></td>
                        <td><span class="fm-badge <?= $badge ?>"><?= esc($status) ?></span></td>
                        <td><?= esc($row['published_at'] ?? '—') ?></td>
                        <td><?= esc($row['updated_at'] ?? '') ?></td>
                        <td>
                            <?php if ($status === 'published'): ?>
                                <form method="post" action="<?= esc(route_to('admin-content-articles-unpublish', $id)) ?>" class="fm-inline-form">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="fm-btn fm-btn--small">Unpublish</button>
                                </form>
                            <?php else: ?>
                                <form method="post" action="<?= esc(route_to('admin-content-articles-publish', $id)) ?>" class="fm-inline-form">
                                    <?= csrf_field() ?>
                                    <label for="publish-at-<?= $id ?>" class="fm-muted">at (optional)</label>
                                    <input type="datetime-local" id="publish-at-<?= $id ?>" name="published_at">
                                    <button type="submit" class="fm-btn fm-btn--small">Publish</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="6">
                            <details>
                                <summary class="fm-muted">Edit content</summary>
                                <form method="post" action="<?= esc(route_to('admin-content-articles-update', $id)) ?>">
                                    <?= csrf_field() ?>
                                    <p><label for="title-<?= $id ?>">Title</label><br>
                                        <input type="text" id="title-<?= $id ?>" name="title" maxlength="191"
                                               value="<?= esc($row['title'] ?? '') ?>" required></p>
                                    <p><label for="body-<?= $id ?>">Body (re-sanitized at write)</label><br>
                                        <textarea id="body-<?= $id ?>" name="body_html" rows="8" cols="80" required><?= esc($row['sanitized_html'] ?? '') ?></textarea></p>
                                    <p><label for="seo-<?= $id ?>">SEO meta (optional JSON)</label><br>
                                        <textarea id="seo-<?= $id ?>" name="seo_meta" rows="3" cols="80"><?= esc($row['seo_meta'] ?? '') ?></textarea></p>
                                    <p><button type="submit" class="fm-btn fm-btn--small">Save article #<?= $id ?></button></p>
                                </form>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <?php if ($pages > 1): ?>
                <nav class="fm-pagination" aria-label="Articles pages">
                    <?php for ($p = 1; $p <= $pages; $p++): ?>
                        <?php if ($p === (int) $page): ?>
                            <strong><?= $p ?></strong>
                        <?php else: ?>
                            <a href="<?= esc(site_url('admin/content/articles')) ?>?page=<?= $p ?>"><?= $p ?></a>
                        <?php endif; ?>
                    <?php endfor; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?= $this->endSection() ?>
