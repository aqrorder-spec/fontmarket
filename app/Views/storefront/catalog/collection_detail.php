<?php declare(strict_types=1);
/**
 * Storefront: public collection detail (CAT-009 — a visible curated
 * collection with its ordered PUBLISHED product cards).
 *
 * ViewModel-only (PRD §27.3/27.6). esc() on every dynamic output; states:
 * empty collection (curated but nothing published yet), ordered product
 * cards linking to the public product detail.
 *
 * @var string                      $title
 * @var array<string, mixed>        $collection
 * @var list<array<string, mixed>>  $products
 */
$title       = $title ?? 'Font collection';
$collection  = $collection ?? [];
$products    = $products ?? [];
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-catalog">
    <header class="fm-catalog__header">
        <h1><?= esc($collection['title'] ?? '') ?></h1>
        <p class="fm-muted"><a href="/catalog/collections">All collections</a>
           · <?= count($products) ?> published font families</p>
        <?php if (! empty($collection['description'])): ?>
            <p><?= nl2br(esc($collection['description'])) ?></p>
        <?php endif; ?>
    </header>

    <?php if ($products === []): ?>
        <div class="fm-empty" role="status">
            <p>Nothing published in this collection yet.</p>
        </div>
    <?php else: ?>
        <div class="fm-grid">
            <?php foreach ($products as $product): ?>
                <article class="fm-card">
                    <a class="fm-card-cover" href="/catalog/products/<?= esc($product['slug'] ?? '') ?>"
                       aria-hidden="true" tabindex="-1">Aa</a>
                    <div class="fm-card-body">
                        <h2 class="fm-card-title">
                            <a href="/catalog/products/<?= esc($product['slug'] ?? '') ?>">
                                <?= esc($product['display_name'] ?? '') ?>
                            </a>
                        </h2>
                        <p class="fm-card-meta">
                            <?= esc($product['family_name'] ?? '') ?>
                            <?php if (! empty($product['foundry'])): ?> · <?= esc($product['foundry']) ?><?php endif; ?>
                        </p>
                        <?php if (isset($product['price_amount_minor']) && $product['price_amount_minor'] !== null): ?>
                            <p class="fm-money">
                                <?= esc(number_format(((int) $product['price_amount_minor']) / 100, 2)) ?>
                                <?= esc($product['currency'] ?? '') ?>
                            </p>
                        <?php else: ?>
                            <p class="fm-card-meta">Pricing to be configured</p>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
