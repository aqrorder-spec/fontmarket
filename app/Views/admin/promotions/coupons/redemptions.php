<?php declare(strict_types=1);
/**
 * Admin: coupon redemption ledger (PRD §6.10 MKT — per-coupon usage rows;
 * promotions.coupons.manage surface).
 *
 * ViewModel-only. esc() on every dynamic output.
 *
 * @var string                     $title
 * @var array<string, mixed>        $coupon ViewModel row (CouponView::toArray)
 * @var int                        $coupon_id
 * @var list<array<string, mixed>>|null $rows
 */
$title     = $title ?? 'Coupon redemptions';
$coupon    = $coupon ?? [];
$coupon_id = (int) ($coupon_id ?? 0);
$rows      = $rows ?? null;
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Coupon redemptions — <?= esc((string) ($coupon['code'] ?? '')) ?></h1>
    <p class="fm-muted">Every row is one PLACED order that redeemed this
       coupon (UNIQUE per order); the code + rules snapshots are the
       purchase-time facts and never change with later coupon edits.</p>

    <?php if (session('message') !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>
    <?php if (session('error') !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>

    <p>
        <a class="fm-btn" href="<?= esc(route_to('admin-promotions-coupons')) ?>">Back to coupons</a>
    </p>

    <?php if ($rows === null): ?>
        <div class="fm-flash fm-flash--error" role="alert">Loading the ledger failed. Please try again.</div>
    <?php elseif ($rows === []): ?>
        <div class="fm-empty" role="status"><p>No redemptions recorded yet.</p></div>
    <?php else: ?>
        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">Order</th>
                <th scope="col">Buyer</th>
                <th scope="col">Code snapshot</th>
                <th scope="col">Discount share</th>
                <th scope="col">Redeemed at</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td>#<?= (int) $row['order_id'] ?></td>
                    <td>#<?= (int) $row['buyer_id'] ?></td>
                    <td><?= esc($row['code_snapshot']) ?></td>
                    <td><?= number_format((int) $row['discount_minor'] / 100, 2) ?></td>
                    <td><?= esc($row['created_at'] ?? '—') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
