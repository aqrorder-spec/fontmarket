<?php declare(strict_types=1);
/**
 * Storefront: public blog listing (D05-BUILD-01; CNT-001 published-only
 * reads — the deterministic gate resolved in the query service).
 *
 * ViewModel-only (PRD §27.3/27.6): the controller passed capability-free
 * card rows; no queries here. esc() on every dynamic output; states:
 * empty listing. Reuses the storefront card classes (fm-card family).
 *
 * @var string $title
 * @var list<array<string, mixed>> $articles
 */
$title    = $title ?? 'Blog';
$articles = $articles ?? [];
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section>
    <header>
        <h1>Blog</h1>
        <p class="fm-muted">Published articles and marketplace updates. Drafts,
            unpublished pieces and future-dated posts are never listed here.</p>
    </header>

    <?php if ($articles === []): ?>
        <div class="fm-empty" role="status">
            <p>No articles published yet.</p>
            <p><a class="fm-btn fm-btn--ghost" href="/">Back to the catalog</a></p>
        </div>
    <?php else: ?>
        <div class="fm-grid">
            <?php foreach ($articles as $article): ?>
                <article class="fm-card">
                    <div class="fm-card-body">
                        <h2 class="fm-card-title">
                            <a href="/blog/<?= esc($article['slug']) ?>"><?= esc($article['title']) ?></a>
                        </h2>
                        <?php if (! empty($article['published_at'])): ?>
                            <p class="fm-card-meta">Published <?= esc($article['published_at']) ?></p>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
