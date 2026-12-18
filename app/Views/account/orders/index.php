<?php declare(strict_types=1); ?>
<?= $this->extend('layouts/public') ?>

<?php
/**
 * Account orders index (PAY-001; CHK-003 read side; PRD §4.2 "Riwayat
 * pesanan pembeli"). ViewModel-only data passed by
 * Modules\Order\Presentation\Account\OrdersController:
 *   $title, $orders (summary rows + display fields), $pagination,
 *   $page, $ordersError.
 * No queries, no permission computation, no money math (display strings
 * were built by the controller — RBAC-REQ-02 / FRONTEND-DATA-01);
 * esc() on every dynamic output.
 *
 * @var string $title
 * @var list<array<string, mixed>> $orders
 * @var array<string, int|bool|string|null> $pagination
 * @var int|null $page
 * @var string|null $ordersError
 */
?>
<?= $this->section('content') ?>
<div class="fm-account">
    <h1>Your orders</h1>

    <?php if ($ordersError !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc($ordersError) ?></div>
    <?php endif; ?>

    <?php if ($orders === []): ?>
        <?php if ($ordersError === null): ?>
            <div class="fm-empty" role="status">
                <p>No orders yet — your completed checkouts will appear here.</p>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <table class="fm-table">
            <thead>
                <tr>
                    <th scope="col">Order</th>
                    <th scope="col">Placed</th>
                    <th scope="col">Items</th>
                    <th scope="col">Total</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($orders as $order): ?>
                    <tr>
                        <td>
                            <a href="/account/orders/<?= esc((string) ($order['order_number'] ?? '')) ?>">
                                <?= esc((string) ($order['order_number'] ?? '')) ?>
                            </a>
                        </td>
                        <td><?= esc((string) ($order['placed_at'] ?? '—')) ?></td>
                        <td><?= esc((string) (int) ($order['item_count'] ?? 0)) ?></td>
                        <td class="fm-money"><?= esc((string) ($order['total_display'] ?? '')) ?></td>
                        <td>
                            <span class="fm-badge <?= esc((string) ($order['status_class'] ?? 'fm-badge')) ?>">
                                <?= esc(str_replace('_', ' ', (string) ($order['status'] ?? ''))) ?>
                            </span>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($pagination !== null): ?>
            <nav class="fm-pagination" aria-label="Orders pagination">
                <?php if ((bool) ($pagination['hasPrevious'] ?? false) && ($pagination['prevUrl'] ?? null) !== null): ?>
                    <a class="fm-btn fm-btn--ghost" href="<?= esc((string) $pagination['prevUrl']) ?>">Previous</a>
                <?php endif; ?>
                <span class="fm-muted">
                    Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?>
                    (<?= esc((string) ($pagination['total'] ?? 0)) ?> orders)
                </span>
                <?php if ((bool) ($pagination['hasNext'] ?? false) && ($pagination['nextUrl'] ?? null) !== null): ?>
                    <a class="fm-btn fm-btn--ghost" href="<?= esc((string) $pagination['nextUrl']) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
