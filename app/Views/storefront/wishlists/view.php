<?php declare(strict_types=1);
/**
 * Storefront: public wishlist collection view (PRD v2.2 §6.11 ENG;
 * ADR-0026 §7).
 *
 * ViewModel-only (PRD §27.3/27.6): $wishlist (WishlistView::toArray —
 * items are LIVE Catalog cards; unavailable entries carry a null name
 * and an `available => false` flag, never a purchasable product
 * rendering). ZERO queries here; esc() on every dynamic output.
 *
 * @var string                $title
 * @var array<string, mixed>  $wishlist
 * @var bool                  $is_owner
 */
$title     = $title ?? 'Wishlist';
$wishlist  = $wishlist ?? [];
$is_owner  = $is_owner ?? false;
$items     = $wishlist['items'] ?? [];
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<article class="fm-wishlist-view">
    <header class="fm-wishlist-view__header">
        <h1><?= esc((string) ($wishlist['name'] ?? 'Wishlist')) ?></h1>
        <p class="fm-card-meta">
            <?= ($wishlist['visibility'] ?? 'private') === 'public'
                ? 'Public collection'
                : 'Private collection' ?>
            · <?= count($items) ?> font<?= count($items) === 1 ? '' : 's' ?>
        </p>
        <?php if (session('message') !== null): ?>
            <div class="fm-alert fm-alert--success" role="status"><?= esc(session('message')) ?></div>
        <?php endif; ?>
        <?php if (session('error') !== null): ?>
            <div class="fm-alert fm-alert--error" role="alert"><?= esc(session('error')) ?></div>
        <?php endif; ?>
        <?php if ($is_owner): ?>
            <p class="fm-muted">
                You own this collection —
                <a href="<?= esc(route_to('engagement-account-wishlists')) ?>">manage it in your account</a>.
            </p>
        <?php endif; ?>
    </header>

    <?php if ($items === []): ?>
        <p class="fm-muted">This collection is empty.</p>
    <?php else: ?>
        <ul class="fm-wishlist-view__items">
            <?php foreach ($items as $item): ?>
                <?php $available = (bool) ($item['available'] ?? true); ?>
                <li class="fm-card<?= $available ? '' : ' fm-card--unavailable' ?>">
                    <?php if ($available && ! empty($item['slug'])): ?>
                        <h2>
                            <a href="<?= esc(route_to('catalog-products-show', (string) $item['slug'])) ?>">
                                <?= esc((string) ($item['display_name'] ?? '')) ?>
                            </a>
                        </h2>
                        <p class="fm-card-meta">
                            <?= esc((string) ($item['family_name'] ?? '')) ?>
                            <?php if (! empty($item['foundry'])): ?> · <?= esc((string) $item['foundry']) ?><?php endif; ?>
                        </p>
                        <?php if ($item['price_amount_minor'] !== null): ?>
                            <p class="fm-money">
                                <?= esc(number_format(((int) $item['price_amount_minor']) / 100, 2)) ?>
                                <?= esc((string) ($item['currency'] ?? '')) ?>
                            </p>
                        <?php else: ?>
                            <p class="fm-muted">Pricing on the product page.</p>
                        <?php endif; ?>
                    <?php else: ?>
                        <h2>Unavailable font</h2>
                        <p class="fm-muted">This product is no longer available on the marketplace.</p>
                    <?php endif; ?>

                    <?php if ($is_owner): ?>
                        <form method="post"
                              action="<?= esc(route_to('engagement-wishlist-remove-item', (int) ($wishlist['id'] ?? 0), (int) ($item['id'] ?? 0))) ?>">
                            <?= csrf_input() ?>
                            <button type="submit" class="fm-btn">Remove</button>
                        </form>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</article>
<?= $this->endSection() ?>
