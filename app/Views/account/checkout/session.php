<?php declare(strict_types=1); ?>

<?= $this->extend('layouts/public') ?>

<?php
/**
 * Checkout session landing / provider-return page (CHK-001..004; PRD
 * §6.5). ViewModel-only data (PRD §27.3): $title, $session (array|null),
 * $payment (array|null), $sessionError — ZERO queries here; every money
 * value arrives as a pre-formatted display string (money_fmt in the
 * controller — never float math in views, ADR-0010).
 *
 * States rendered (CONVENTIONS.md): error, initiated-with-confirm-form,
 * expired-window, confirmed (payment block + order link), terminal
 * (abandoned/failed/completed). The browser landing here after a
 * provider redirect is NOT proof of payment — the payment block reads
 * the payment-side status resolved server-side (PRD §6.6).
 *
 * @var string $title
 * @var array<string, mixed>|null $session row from CheckoutController::viewModelFor()
 * @var array<string, mixed>|null $payment payment status block (PaymentStatusView shape + display fields)
 * @var string|null $sessionError
 */
?>
<?= $this->section('content') ?>
<div class="fm-checkout">
    <h1><?= esc($title) ?></h1>

    <?php if (session('error') !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if (session('message') !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>

    <?php if ($sessionError !== null || $session === null): ?>
        <p class="fm-muted"><?= esc($sessionError ?? 'This checkout session could not be loaded.') ?></p>
        <p><a class="fm-btn fm-btn--primary" href="<?= esc(route_to('cart-view')) ?>">Back to your cart</a></p>
    <?php else: ?>
        <?php
        /** @var array<string, mixed> $session */
        $ref      = (string) $session['session_ref'];
        $status   = (string) $session['status'];
        $items    = is_array($session['items'] ?? null) ? $session['items'] : [];
        $currency = (string) $session['currency'];
        ?>
        <p>
            Session <strong><?= esc($ref) ?></strong>
            <span class="fm-badge <?= esc($session['status_class']) ?>"><?= esc($status) ?></span>
        </p>
        <p class="fm-muted">
            Totals below were computed server-side at initiation; the
            order you place is re-priced against the live catalog at
            confirmation. Expires: <?= esc($session['expires_at'] ?? 'no window recorded') ?>.
        </p>

        <?php if ($items !== []): ?>
            <ul class="fm-cart__items">
                <?php foreach ($items as $item): ?>
                    <li class="fm-cart__item">
                        <div class="fm-cart__item-info">
                            <span class="fm-cart__item-name">
                                <?php if (! empty($item['product_slug'])): ?>
                                    <a href="<?= esc(route_to('catalog-products-show', (string) $item['product_slug'])) ?>">
                                        <?= esc($item['product_display_name']) ?>
                                    </a>
                                <?php else: ?>
                                    <?= esc($item['product_display_name']) ?>
                                <?php endif; ?>
                            </span>
                            <span class="fm-cart__item-license fm-muted">
                                <?= ! empty($item['template_name']) ? esc($item['template_name']) : 'License option unavailable' ?>
                            </span>
                        </div>
                        <span class="fm-cart__price">
                            <?= esc($item['unit_price_display'] ?? 'Price unavailable') ?>
                            <span class="fm-muted">(<?= (int) $item['quantity'] ?> ×)</span>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="fm-muted">No purchasable items remain in this session.</p>
        <?php endif; ?>

        <table class="fm-checkout__totals" summary="Checkout totals">
            <tbody>
            <tr><th scope="row">Subtotal</th><td><?= esc($session['subtotal_display']) ?></td></tr>
            <tr>
                <th scope="row">Discount</th>
                <td>
                    <?= esc($session['discount_display']) ?>
                    <?php if (! empty($session['coupon_code'])): ?>
                        <span class="fm-badge fm-badge--ok"><?= esc($session['coupon_code']) ?></span>
                    <?php endif; ?>
                </td>
            </tr>
            <tr><th scope="row">Platform fee</th><td><?= esc($session['fee_display']) ?></td></tr>
            <tr><th scope="row">Tax</th><td><?= esc($session['tax_display']) ?></td></tr>
            <tr><th scope="row">Total (<?= esc($currency) ?>)</th><td><strong><?= esc($session['total_display']) ?></strong></td></tr>
            </tbody>
        </table>

        <?php if ($session['can_confirm'] ?? false): ?>
            <section class="fm-checkout__coupon">
                <h2>Coupon</h2>
                <?php if (empty($session['coupon_code'])): ?>
                    <form method="post" action="<?= esc(route_to('checkout-coupon-apply', $ref)) ?>">
                        <?= csrf_field() ?>
                        <label for="coupon-code">Coupon code</label>
                        <input id="coupon-code" type="text" name="coupon_code" maxlength="32" placeholder="SAVE20" required>
                        <button type="submit" class="fm-btn fm-btn--small">Apply coupon</button>
                    </form>
                <?php else: ?>
                    <form method="post" action="<?= esc(route_to('checkout-coupon-remove', $ref)) ?>">
                        <?= csrf_field() ?>
                        <p>
                            Coupon <strong><?= esc($session['coupon_code']) ?></strong> applied —
                            the discount is re-validated at confirmation.
                        </p>
                        <button type="submit" class="fm-btn fm-btn--small">Remove coupon</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>

        <?php if ($session['order_id'] !== null): ?>
            <div class="fm-checkout__placed">
                <p>
                    Order placed —
                    <a href="<?= esc(route_to('orders-index')) ?>">view it in your orders</a>
                    <?php if (! empty($session['payment_attempt_ref'])): ?>
                        <span class="fm-muted">(payment attempt <?= esc($session['payment_attempt_ref']) ?>)</span>
                    <?php endif; ?>
                </p>
            </div>
        <?php endif; ?>

        <?php if ($payment !== null): ?>
            <div class="fm-checkout__payment">
                <h2>Payment status</h2>
                <p>
                    <span class="fm-badge <?= esc($payment['status_class']) ?>">
                        <?= esc($payment['attempt_status'] ?? 'unknown') ?>
                    </span>
                    <?php if (! empty($payment['transaction_status'])): ?>
                        <span class="fm-muted">verified: <?= esc($payment['transaction_status']) ?></span>
                    <?php else: ?>
                        <span class="fm-muted">not confirmed yet</span>
                    <?php endif; ?>
                </p>
                <p class="fm-muted">
                    Provider: <?= esc($payment['provider'] ?? 'unknown') ?> ·
                    Amount: <?= esc($payment['amount_display'] ?? '') ?> ·
                    Updated: <?= esc($payment['updated_at'] ?? 'unknown') ?>
                </p>
                <p class="fm-muted">A browser redirect is never proof of payment — this status comes from the payment provider.</p>
            </div>
        <?php elseif ($session['order_id'] !== null): ?>
            <p class="fm-muted">Payment status is not available yet; refresh this page shortly.</p>
        <?php endif; ?>

        <?php if ($session['can_confirm']): ?>
            <?= $this->include('account/checkout/confirm_form') ?>
        <?php elseif ($status === 'initiated' && ! empty($session['expired'])): ?>
            <div class="fm-alert fm-alert--error" role="alert">
                This checkout window has expired; start a new checkout from your cart.
            </div>
        <?php endif; ?>

        <?php if ($session['can_abandon']): ?>
            <form method="post" action="<?= esc(route_to('checkout-abandon', $ref)) ?>" class="fm-inline-form">
                <?= csrf_input() ?>
                <button type="submit" class="fm-btn fm-btn--ghost">Abandon this checkout</button>
            </form>
        <?php endif; ?>

        <p><a href="<?= esc(route_to('cart-view')) ?>">Back to your cart</a></p>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
