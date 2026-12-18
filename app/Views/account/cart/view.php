<?php declare(strict_types=1); ?>

<?= $this->extend('layouts/public') ?>

<?php
/**
 * Cart view page (CHK-001..005; PRD §6.5 "Keranjang belanja").
 * ViewModel-only data (PRD §27.3): $title, $items, $subtotalMinor,
 * $currency, $itemCount, $hasInactive — ZERO queries here; prices arrive
 * as integer minor units and are formatted for display ONLY through
 * Common\Money\Money (ADR-0010 — never float math in JS or views).
 *
 * States rendered (CONVENTIONS.md): empty, inactive-item warning, error,
 * success. Quantity/remove/clear controls are small POST forms with
 * csrf_input() (progressive enhancement only — no pricing logic in JS,
 * FRONTEND-DATA-01/02).
 *
 * @var string $title
 * @var list<array<string, mixed>> $items rows from Modules\Cart\Application\DTO\CartItemView::toArray()
 * @var int $subtotalMinor
 * @var string|null $currency
 * @var int $itemCount
 * @var bool $hasInactive
 */
?>
<?= $this->section('content') ?>
<div class="fm-cart">
    <h1><?= esc($title) ?></h1>

    <?php if (session('error') !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if (session('message') !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>

    <?php if ($itemCount === 0): ?>
        <p class="fm-muted">Your cart is empty.</p>
        <p><a class="fm-btn fm-btn--primary" href="<?= esc(route_to('catalog-products-index')) ?>">Browse fonts</a></p>
    <?php else: ?>
        <?php if ($hasInactive): ?>
            <div class="fm-alert fm-alert--error" role="alert">
                Some items in your cart are no longer available. Remove them to continue
                to checkout.
            </div>
        <?php endif; ?>

        <ul class="fm-cart__items">
            <?php foreach ($items as $item): ?>
                <li class="fm-cart__item<?= $item['inactive'] ? ' fm-cart__item--inactive' : '' ?>">
                    <div class="fm-cart__item-info">
                        <span class="fm-cart__item-name">
                            <?php if ($item['product_slug'] !== ''): ?>
                                <a href="<?= esc(route_to('catalog-products-show', $item['product_slug'])) ?>">
                                    <?= esc($item['product_display_name']) ?>
                                </a>
                            <?php else: ?>
                                <?= esc($item['product_display_name']) ?>
                            <?php endif; ?>
                        </span>
                        <span class="fm-cart__item-license fm-muted">
                            <?= $item['template_name'] !== '' ? esc($item['template_name']) : 'License option unavailable' ?>
                        </span>
                        <?php if ($item['inactive']): ?>
                            <span class="fm-badge fm-badge--warning">No longer available</span>
                        <?php endif; ?>
                    </div>

                    <form method="post" action="<?= esc(route_to('cart-update-item', (int) $item['item_id'])) ?>" class="fm-inline-form">
                        <?= csrf_input() ?>
                        <label for="quantity-<?= (int) $item['item_id'] ?>">Quantity</label>
                        <input type="number" id="quantity-<?= (int) $item['item_id'] ?>" name="quantity"
                               min="0" max="99" value="<?= (int) $item['quantity'] ?>">
                        <button type="submit" class="fm-btn fm-btn--ghost">Update</button>
                    </form>

                    <?php if ($item['inactive']): ?>
                        <span class="fm-cart__price fm-muted">Price unavailable</span>
                    <?php else: ?>
                        <span class="fm-cart__price">
                            <?= esc(money_fmt(\Common\Money\Money::fromMinor((int) $item['unit_price_minor'], (string) $item['currency']))) ?>
                            <span class="fm-muted">(<?= (int) $item['quantity'] ?> ×
                                <?= esc(money_fmt(\Common\Money\Money::fromMinor((int) $item['unit_price_minor'], (string) $item['currency']))) ?>)</span>
                        </span>
                    <?php endif; ?>

                    <form method="post" action="<?= esc(route_to('cart-remove-item', (int) $item['item_id'])) ?>" class="fm-inline-form">
                        <?= csrf_input() ?>
                        <button type="submit" class="fm-btn fm-btn--ghost">Remove</button>
                    </form>
                </li>
            <?php endforeach; ?>
        </ul>

        <?php if ($currency !== null): ?>
            <div class="fm-cart__subtotal">
                <strong>Subtotal</strong>
                <span>
                    <?= esc(money_fmt(\Common\Money\Money::fromMinor((int) $subtotalMinor, (string) $currency))) ?>
                </span>
                <span class="fm-muted">(<?= (int) $itemCount ?> item<?= $itemCount === 1 ? '' : 's' ?>; taxes/checkout
                    totals are computed at checkout)</span>
            </div>
        <?php endif; ?>

        <form method="post" action="<?= esc(route_to('cart-clear')) ?>" class="fm-inline-form">
            <?= csrf_input() ?>
            <button type="submit" class="fm-btn fm-btn--ghost">Clear cart</button>
        </form>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
