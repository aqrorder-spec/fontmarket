<?php declare(strict_types=1);
/**
 * Admin: coupon management (PRD §6.10 MKT — promotions.coupons.manage
 * surface, admin only).
 *
 * ViewModel-only (PRD §27.3/27.6). States: load error, empty list,
 * create form, per-row update form (all coupon rules), activate/
 * deactivate actions, redemption ledger link. esc() on every dynamic
 * output; CSRF token in every form.
 *
 * @var string                     $title
 * @var list<array<string, mixed>> $coupons ViewModel rows from AdminCouponsController::viewModel()
 * @var string|null                $error  load error
 */
$title   = $title ?? 'Coupons';
$coupons = $coupons ?? [];
$error   = $error ?? null;
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Coupons</h1>
    <p class="fm-muted">Coupon rules validated server-side at checkout: usage
       limits, validity window, minimum cart amount and eligible license
       types. Every placed order carries its own coupon snapshot.</p>

    <?php if (session('message') !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>
    <?php if (session('error') !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc($error) ?></div>
    <?php endif; ?>

    <section class="fm-admin__section">
        <h2>Create coupon</h2>
        <form method="post" action="<?= esc(route_to('admin-promotions-coupons-store')) ?>">
            <?= csrf_field() ?>
            <?= $this->include('admin/promotions/coupons/_form_body') ?>
            <p><button type="submit" class="fm-btn fm-btn--primary">Create coupon</button></p>
        </form>
    </section>

    <section class="fm-admin__section">
        <h2>Existing coupons</h2>
        <?php if ($coupons === []): ?>
            <div class="fm-empty" role="status"><p>No coupons yet.</p></div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Code</th>
                    <th scope="col">Discount</th>
                    <th scope="col">Usage</th>
                    <th scope="col">Window</th>
                    <th scope="col">Min cart</th>
                    <th scope="col">Eligible licenses</th>
                    <th scope="col">State</th>
                    <th scope="col">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($coupons as $coupon): ?>
                    <tr>
                        <td><strong><?= esc($coupon['code']) ?></strong></td>
                        <td><?= esc($coupon['value_display']) ?></td>
                        <td>
                            <?= (int) ($coupon['redemption_count'] ?? 0) ?> redeemed
                            <?php if ($coupon['usage_limit_global'] !== null): ?>
                                / <?= (int) $coupon['usage_limit_global'] ?> global
                            <?php endif; ?>
                            <?php if ($coupon['usage_limit_per_user'] !== null): ?>
                                / <?= (int) $coupon['usage_limit_per_user'] ?> per user
                            <?php endif; ?>
                        </td>
                        <td>
                            <?= esc($coupon['starts_at'] ?? '—') ?> → <?= esc($coupon['ends_at'] ?? 'open') ?>
                        </td>
                        <td><?= esc($coupon['min_cart_display'] ?? '—') ?></td>
                        <td><?= esc($coupon['templates_display'] ?? 'all') ?></td>
                        <td>
                            <span class="fm-badge <?= $coupon['is_active'] ? 'fm-badge--ok' : 'fm-badge--muted' ?>">
                                <?= $coupon['is_active'] ? 'active' : 'inactive' ?>
                            </span>
                        </td>
                        <td>
                            <a class="fm-btn fm-btn--small" href="<?= esc(route_to('admin-promotions-coupons-redemptions', (int) $coupon['id'])) ?>">Ledger</a>
                            <?php if ($coupon['is_active']): ?>
                                <form method="post" action="<?= esc(route_to('admin-promotions-coupons-deactivate', (int) $coupon['id'])) ?>" class="fm-inline-form">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="fm-btn fm-btn--small">Deactivate</button>
                                </form>
                            <?php else: ?>
                                <form method="post" action="<?= esc(route_to('admin-promotions-coupons-activate', (int) $coupon['id'])) ?>" class="fm-inline-form">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="fm-btn fm-btn--small">Activate</button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="8">
                            <details>
                                <summary class="fm-muted">Edit rules</summary>
                                <form method="post" action="<?= esc(route_to('admin-promotions-coupons-update', (int) $coupon['id'])) ?>">
                                    <?= csrf_field() ?>
                                    <?= $this->include('admin/promotions/coupons/_form_body', ['coupon' => $coupon]) ?>
                                    <p><button type="submit" class="fm-btn fm-btn--primary fm-btn--small">Save rules</button></p>
                                </form>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>
<?= $this->endSection() ?>
