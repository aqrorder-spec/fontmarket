<?php declare(strict_types=1);
/**
 * Storefront: public article detail (D05-BUILD-01; CNT-001).
 *
 * ViewModel-only (PRD §27.3/27.6). The body renders RAW because it IS
 * the sanitizer's output — the only form ever persisted (raw input
 * never reaches storage; CNT-001's write half). Everything else
 * (title, slug, dates) is escaped.
 *
 * @var string $title
 * @var array<string, mixed> $article
 */
$article = $article ?? [];
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<article class="fm-card">
    <div class="fm-card-body">
        <h1><?= esc($article['title']) ?></h1>
        <?php if (! empty($article['published_at'])): ?>
            <p class="fm-card-meta">Published <?= esc($article['published_at']) ?></p>
        <?php endif; ?>

        <div class="fm-article__body"><?= $article['sanitized_html'] ?></div>

        <p><a class="fm-btn fm-btn--ghost" href="/blog">Back to the blog</a></p>
    </div>
</article>
<?= $this->endSection() ?>
