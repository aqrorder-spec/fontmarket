<?php declare(strict_types=1);
/**
 * Storefront: public collections index (CAT-009 — visible platform-curated
 * collections with their published product counts).
 *
 * ViewModel-only (PRD §27.3/27.6): the controller passed capability-free
 * collection card arrays. esc() on every dynamic output; states: empty
 * index, collection cards linking to the detail page.
 *
 * @var string                       $title
 * @var list<array<string, mixed>>   $collections
 */
$title       = $title ?? 'Font collections';
$collections = $collections ?? [];
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-catalog">
    <header class="fm-catalog__header">
        <h1>Font collections</h1>
        <p class="fm-muted">Curated groups of published font families. Hidden
           collections never appear here; attached unpublished products are
           never listed inside a collection.</p>
    </header>

    <?php if ($collections === []): ?>
        <div class="fm-empty" role="status">
            <p>No collections curated yet — check back soon.</p>
        </div>
    <?php else: ?>
        <div class="fm-grid">
            <?php foreach ($collections as $collection): ?>
                <article class="fm-card">
                    <a class="fm-card-cover" href="/catalog/collections/<?= esc($collection['slug'] ?? '') ?>"
                       aria-hidden="true" tabindex="-1">Aa</a>
                    <div class="fm-card-body">
                        <h2 class="fm-card-title">
                            <a href="/catalog/collections/<?= esc($collection['slug'] ?? '') ?>">
                                <?= esc($collection['title'] ?? '') ?>
                            </a>
                        </h2>
                        <p class="fm-card-meta">
                            <?= (int) ($collection['productCount'] ?? 0) ?> published font families
                        </p>
                        <?php if (! empty($collection['description'])): ?>
                            <p class="fm-card-meta"><?= esc($collection['description']) ?></p>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
