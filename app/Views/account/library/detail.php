<?php declare(strict_types=1);
/**
 * Purchase library detail (LIC-004). ViewModel-only data:
 * $title, $entitlement (EntitlementDetail::toArray() + $entitlement['price']
 * Common\Money\Money|null). esc() on every dynamic output; money_fmt() is
 * the shared presentation helper; usage limits render as data rows — no
 * business interpretation happens here (terms are the frozen snapshot).
 *
 * @var string $title
 * @var array<string, mixed> $entitlement
 * @var \Common\Money\Money|null $entitlement['price']
 */
$title       = $title ?? 'License detail';
$entitlement = $entitlement ?? [];

$terms      = is_array($entitlement['terms'] ?? null) ? $entitlement['terms'] : [];
$usageLimits = is_array($terms['usage_limits'] ?? null) ? $terms['usage_limits'] : [];

$statusLabels = [
    'active'  => 'Active',
    'revoked' => 'Revoked',
];
?>
<?= $this->extend('layouts/public') ?>
<?= $this->section('content') ?>
<section class="fm-library-detail">
    <header class="fm-library__header">
        <h1><?= esc($entitlement['product_display_name'] ?? '') ?></h1>
        <p class="fm-muted">License detail for order <?= esc($entitlement['order_number'] ?? '') ?></p>
    </header>

    <dl class="fm-account__facts">
        <dt>Status</dt>
        <dd>
            <?php
            $status = (string) ($entitlement['status'] ?? '');
            ?>
            <span class="fm-badge<?= $status === 'active' ? ' fm-badge--ok' : '' ?>">
                <?= esc($statusLabels[$status] ?? $status) ?>
            </span>
            <?php if (! empty($entitlement['status_reason'])): ?>
                <span class="fm-muted">— <?= esc($entitlement['status_reason']) ?></span>
            <?php endif; ?>
        </dd>

        <dt>Granted</dt>
        <dd><?= esc($entitlement['granted_at'] ?? '—') ?></dd>

        <dt>Order</dt>
        <dd class="fm-mono"><?= esc($entitlement['order_number'] ?? '') ?> (#<?= esc((string) ($entitlement['order_id'] ?? 0)) ?>)</dd>

        <dt>Paid at</dt>
        <dd><?= esc($entitlement['paid_at'] ?? '—') ?></dd>

        <?php if (isset($entitlement['asset_version_id']) && $entitlement['asset_version_id'] !== null): ?>
            <dt>Asset version</dt>
            <dd class="fm-mono">#<?= esc((string) $entitlement['asset_version_id']) ?></dd>
        <?php endif; ?>

        <dt>Price basis at purchase</dt>
        <dd>
            <?php if (($entitlement['price'] ?? null) instanceof \Common\Money\Money): ?>
                <?= esc(money_fmt($entitlement['price'])) ?>
            <?php else: ?>
                <span class="fm-muted">Not recorded</span>
            <?php endif; ?>
        </dd>

        <dt>Terms version</dt>
        <dd class="fm-mono"><?= esc($entitlement['template_version'] ?? 'snapshot (unversioned)') ?></dd>
    </dl>

    <h2>License terms (frozen at purchase)</h2>
    <div class="fm-license-terms">
        <p><strong><?= esc($terms['name'] ?? 'Purchased license') ?></strong></p>

        <?php if (! empty($terms['description'])): ?>
            <p><?= esc($terms['description']) ?></p>
        <?php endif; ?>

        <?php if ($usageLimits !== []): ?>
            <h3>Usage limits</h3>
            <ul>
                <?php foreach ($usageLimits as $limit): ?>
                    <?php
                    $kind  = is_array($limit) ? (string) ($limit['kind'] ?? '') : '';
                    $value = is_array($limit) ? (string) ($limit['limit'] ?? '') : '';
                    ?>
                    <?php if ($kind !== ''): ?>
                        <li><?= esc(ucfirst($kind)) ?>: <?= esc($value) ?></li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="fm-muted">No usage-limit dimensions were recorded with this purchase.</p>
        <?php endif; ?>
    </div>

    <div class="fm-library-detail__note" role="note">
        <p class="fm-muted">File downloads land with the delivery module (next wave) — this license
            already authorizes them once the delivery surface exists.</p>
    </div>

    <div class="fm-actions">
        <a class="fm-btn fm-btn--primary" href="<?= esc(route_to('library-receipt', (int) ($entitlement['id'] ?? 0))) ?>">View receipt</a>
        <a class="fm-btn fm-btn--ghost" href="/account/library">Back to library</a>
    </div>
</section>
<?= $this->endSection() ?>
