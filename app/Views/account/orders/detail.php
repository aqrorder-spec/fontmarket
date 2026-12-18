<?php declare(strict_types=1); ?>
<?= $this->extend('layouts/public') ?>

<?php
/**
 * Account order detail (PAY-001; CHK-003: the frozen snapshot as a
 * receipt). ViewModel-only data passed by
 * Modules\Order\Presentation\Account\OrdersController:
 *   $title, $order (detail payload with display fields) or null,
 *   $detailError.
 * Item rows carry decoded license snapshot fields (template name),
 * product/creator identity snapshots, unit/total display strings and the
 * quantity; $order['status_history'] is the timeline rows (newest first).
 * No queries, no permission computation; esc() on every dynamic output.
 *
 * @var string $title
 * @var array<string, mixed>|null $order
 * @var string|null $detailError
 */
?>
<?= $this->section('content') ?>
<div class="fm-account">
    <h1>Order detail</h1>

    <?php if ($detailError !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc($detailError) ?></div>
    <?php endif; ?>

    <?php if ($order !== null): ?>
        <header class="fm-order-header">
            <h2 class="fm-order-number"><?= esc((string) ($order['order_number'] ?? '')) ?></h2>
            <p class="fm-card-meta">
                Placed <?= esc((string) ($order['placed_at'] ?? '—')) ?>
                <?php if (! empty($order['paid_at'])): ?> · Paid <?= esc((string) $order['paid_at']) ?><?php endif; ?>
            </p>
            <p>
                <span class="fm-badge <?= esc((string) ($order['status_class'] ?? 'fm-badge')) ?>">
                    <?= esc(str_replace('_', ' ', (string) ($order['status'] ?? ''))) ?>
                </span>
            </p>
        </header>

        <?php $items = is_array($order['items'] ?? null) ? $order['items'] : []; ?>
        <?php if ($items === []): ?>
            <div class="fm-empty" role="note">
                <p>No item snapshot rows are stored for this order.</p>
            </div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                    <tr>
                        <th scope="col">Product</th>
                        <th scope="col">Creator</th>
                        <th scope="col">License</th>
                        <th scope="col">Unit price</th>
                        <th scope="col">Quantity</th>
                        <th scope="col">Line total</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($items as $item): ?>
                        <tr>
                            <td>
                                <a href="/catalog/products/<?= esc((string) ($item['product_slug'] ?? '')) ?>">
                                    <?= esc((string) ($item['product_display_name'] ?? '')) ?>
                                </a>
                            </td>
                            <td><?= esc((string) ($item['creator_display_name'] ?? '')) ?></td>
                            <td><?= esc((string) ($item['license_template_name'] ?? 'See order terms')) ?></td>
                            <td class="fm-money"><?= esc((string) ($item['unit_price_display'] ?? '')) ?></td>
                            <td><?= esc((string) (int) ($item['quantity'] ?? 1)) ?></td>
                            <td class="fm-money"><?= esc((string) ($item['total_display'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <section class="fm-order-totals" aria-label="Order totals">
            <h3>Totals</h3>
            <dl class="fm-account__facts">
                <dt>Subtotal</dt>
                <dd class="fm-money"><?= esc((string) ($order['subtotal_display'] ?? '')) ?></dd>

                <?php if ((int) ($order['discount_minor'] ?? 0) > 0): ?>
                    <dt>Discount</dt>
                    <dd class="fm-money">−<?= esc((string) ($order['discount_display'] ?? '')) ?></dd>
                <?php endif; ?>

                <?php if ((int) ($order['fee_minor'] ?? 0) > 0): ?>
                    <dt>Platform fee</dt>
                    <dd class="fm-money"><?= esc((string) ($order['fee_display'] ?? '')) ?></dd>
                <?php endif; ?>

                <?php if ((int) ($order['tax_minor'] ?? 0) > 0): ?>
                    <dt>Tax</dt>
                    <dd class="fm-money"><?= esc((string) ($order['tax_display'] ?? '')) ?></dd>
                <?php endif; ?>

                <dt>Total</dt>
                <dd class="fm-money fm-money--strong"><?= esc((string) ($order['total_display'] ?? '')) ?></dd>
            </dl>
        </section>

        <?php $history = is_array($order['status_history'] ?? null) ? $order['status_history'] : []; ?>
        <section class="fm-order-timeline" aria-label="Order status timeline">
            <h3>Status timeline</h3>
            <?php if ($history === []): ?>
                <p class="fm-muted">No status history recorded.</p>
            <?php else: ?>
                <ol class="fm-timeline">
                    <?php foreach ($history as $entry): ?>
                        <li>
                            <span class="fm-badge"><?= esc(str_replace('_', ' ', (string) ($entry['to_status'] ?? ''))) ?></span>
                            <span class="fm-muted">
                                <?= esc((string) ($entry['created_at'] ?? '')) ?>
                                <?php if (! empty($entry['reason'])): ?> — <?= esc((string) $entry['reason']) ?><?php endif; ?>
                            </span>
                            <?php if (! empty($entry['provider_reference'])): ?>
                                <span class="fm-muted">provider reference: <?= esc((string) $entry['provider_reference']) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>

        <p><a class="fm-btn fm-btn--ghost" href="/account/orders">Back to your orders</a></p>
    <?php elseif ($detailError === null): ?>
        <div class="fm-empty" role="status">
            <p>Order not found.</p>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
