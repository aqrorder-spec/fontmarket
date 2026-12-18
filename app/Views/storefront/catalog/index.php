<?php declare(strict_types=1);
/**
 * Storefront: public catalog listing (CAT-007: published products only).
 *
 * ViewModel-only (PRD §27.3/27.6): the controller passed filter values,
 * capability-free row arrays, and pagination data; no queries, no
 * permission resolution here. esc() on every dynamic output; states:
 * empty listing, filter chips (active taxonomy values only — CAT-003),
 * pagination.
 *
 * @var string $title
 * @var list<array<string, mixed>> $products
 * @var array<string, string>      $filters
 * @var list<array<string, mixed>> $categories
 * @var array<string, int|bool>|null $pagination
 * @var bool $categoriesOnly
 */
$title         = $title ?? 'Browse fonts';
$products      = $products ?? [];
$filters       = $filters ?? [];
$categories    = $categories ?? [];
$pagination    = $pagination ?? null;
$categoriesOnly = $categoriesOnly ?? false;
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-catalog">
    <header class="fm-catalog__header">
        <h1>Browse font families</h1>
        <?php if ($categoriesOnly): ?>
            <p class="fm-muted">Active filter categories (CAT-003: only active values are offered).</p>
        <?php else: ?>
            <p class="fm-muted">Every product is a published font family. Drafts and
                products under review are never listed here.</p>
        <?php endif; ?>
    </header>

    <?php if ($categories !== []): ?>
        <nav class="fm-catalog__filters" aria-label="Category filters">
            <?php if ($categoriesOnly): ?>
                <span class="fm-muted">Categories:</span>
            <?php else: ?>
                <a class="fm-btn fm-btn--ghost<?= ($filters['categorySlug'] ?? '') === '' ? ' fm-filter--current' : '' ?>"
                   href="/catalog/products">All</a>
            <?php endif; ?>
            <?php foreach ($categories as $category): ?>
                <?php if ($categoriesOnly): ?>
                    <span class="fm-badge fm-badge--ok"><?= esc($category['name'] ?? '') ?></span>
                <?php else: ?>
                    <a class="fm-btn fm-btn--ghost<?= ($filters['categorySlug'] ?? '') === ($category['slug'] ?? '') ? ' fm-filter--current' : '' ?>"
                       href="/catalog/products?category=<?= esc($category['slug'] ?? '') ?>">
                        <?= esc($category['name'] ?? '') ?>
                    </a>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>
    <?php endif; ?>

    <?php if ($categoriesOnly): ?>
        <div class="fm-empty" role="note">
            <p>Use the category links above to browse the catalog.</p>
        </div>
    <?php elseif ($products === []): ?>
        <div class="fm-empty" role="status">
            <p>No published products yet — check back soon.</p>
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

        <?php if ($pagination !== null): ?>
            <nav class="fm-pagination" aria-label="Products pagination">
                <?php if ((bool) ($pagination['hasPrevious'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost"
                       href="/catalog/products<?= $filters !== [] ? '?' . esc(http_build_query($filters)) . '&amp;' : '?' ?>page=<?= esc((string) max(1, (int) ($pagination['page'] ?? 1) - 1)) ?>">Previous</a>
                <?php endif; ?>
                <span class="fm-muted">
                    Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?>
                    (<?= esc((string) ($pagination['total'] ?? 0)) ?> products)
                </span>
                <?php if ((bool) ($pagination['hasNext'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost"
                       href="/catalog/products<?= $filters !== [] ? '?' . esc(http_build_query($filters)) . '&amp;' : '?' ?>page=<?= esc((string) ((int) ($pagination['page'] ?? 1) + 1)) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
