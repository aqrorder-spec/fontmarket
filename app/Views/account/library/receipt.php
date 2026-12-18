<?php declare(strict_types=1);
/**
 * License receipt (LIC-006, SHOULD). ViewModel-only data:
 * $title, $receipt (LicenseReceiptQuery::receiptFor shape),
 * $orderTotal/$itemTotal/$unitPrice/$licensePrice Common\Money\Money.
 * esc() on every dynamic output; money_fmt() is the shared presentation
 * helper. The verification hash block renders the deterministic digest —
 * its inputs are printed next to it so the document can be checked
 * against the order + the purchased terms version. Print-friendly: the
 * layout stays a single narrow column (progressive print stylesheet can
 * hook .fm-receipt later — no JS needed).
 *
 * @var string $title
 * @var array<string, mixed> $receipt
 * @var \Common\Money\Money $orderTotal
 * @var \Common\Money\Money $itemTotal
 * @var \Common\Money\Money $unitPrice
 * @var \Common\Money\Money $licensePrice
 */
$title       = $title ?? 'License receipt';
$receipt     = $receipt ?? [];
$entitlement = is_array($receipt['entitlement'] ?? null) ? $receipt['entitlement'] : [];
$order       = is_array($receipt['order'] ?? null) ? $receipt['order'] : [];
$item        = is_array($receipt['item'] ?? null) ? $receipt['item'] : [];
$license     = is_array($receipt['license'] ?? null) ? $receipt['license'] : [];
$terms       = is_array($license['terms'] ?? null) ? $license['terms'] : [];
$usageLimits = is_array($terms['usage_limits'] ?? null) ? $terms['usage_limits'] : [];
$hash        = (string) ($receipt['verification_hash'] ?? '');
?>
<?= $this->extend('layouts/public') ?>
<?= $this->section('content') ?>
<section class="fm-receipt">
    <header class="fm-receipt__header">
        <h1>License receipt</h1>
        <p class="fm-muted">Proof of purchase — verifiable against order <?= esc($order['order_number'] ?? '') ?>
            and the purchased license terms version.</p>
    </header>

    <dl class="fm-account__facts">
        <dt>Product</dt>
        <dd><strong><?= esc($item['product_display_name'] ?? '') ?></strong></dd>

        <dt>Order</dt>
        <dd class="fm-mono"><?= esc($order['order_number'] ?? '') ?></dd>

        <dt>Entitlement</dt>
        <dd class="fm-mono">#<?= esc((string) ($entitlement['id'] ?? 0)) ?></dd>

        <dt>Order status</dt>
        <dd><?= esc($order['status'] ?? '') ?></dd>

        <dt>Placed / paid</dt>
        <dd><?= esc($order['placed_at'] ?? '—') ?> / <?= esc($order['paid_at'] ?? '—') ?></dd>

        <dt>License status</dt>
        <dd><?= esc($entitlement['status'] ?? '') ?></dd>

        <dt>Granted</dt>
        <dd><?= esc($entitlement['granted_at'] ?? '—') ?></dd>

        <?php if (isset($entitlement['asset_version_id']) && $entitlement['asset_version_id'] !== null): ?>
            <dt>Asset version</dt>
            <dd class="fm-mono">#<?= esc((string) $entitlement['asset_version_id']) ?></dd>
        <?php endif; ?>
    </dl>

    <h2>Order basis</h2>
    <table class="fm-table">
        <tbody>
        <tr>
            <th scope="row">Quantity</th>
            <td class="fm-mono"><?= esc((string) ($item['quantity'] ?? 1)) ?></td>
        </tr>
        <tr>
            <th scope="row">Unit price (license basis)</th>
            <td class="fm-money"><?= esc(money_fmt($unitPrice ?? \Common\Money\Money::zero('USD'))) ?></td>
        </tr>
        <tr>
            <th scope="row">Item total</th>
            <td class="fm-money"><?= esc(money_fmt($itemTotal ?? \Common\Money\Money::zero('USD'))) ?></td>
        </tr>
        <tr>
            <th scope="row">Order total</th>
            <td class="fm-money"><?= esc(money_fmt($orderTotal ?? \Common\Money\Money::zero('USD'))) ?></td>
        </tr>
        </tbody>
    </table>

    <h2>License terms at purchase (frozen)</h2>
    <div class="fm-license-terms">
        <p><strong><?= esc($terms['name'] ?? 'Purchased license') ?></strong>
            <span class="fm-muted"> — version <?= esc($license['template_version'] ?? 'snapshot (unversioned)') ?></span></p>

        <?php if (! empty($terms['description'])): ?>
            <p><?= esc($terms['description']) ?></p>
        <?php endif; ?>

        <?php if ($usageLimits !== []): ?>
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
        <?php endif; ?>
    </div>

    <div class="fm-receipt__verify" role="note">
        <h2>Verification</h2>
        <p class="fm-muted">Deterministic digest of the stored purchase facts
            (order number | entitlement id | terms version | license price basis).</p>
        <ul class="fm-receipt__inputs">
            <li>Order number: <span class="fm-mono"><?= esc($order['order_number'] ?? '') ?></span></li>
            <li>Entitlement: <span class="fm-mono">#<?= esc((string) ($entitlement['id'] ?? 0)) ?></span></li>
            <li>Terms version: <span class="fm-mono"><?= esc($license['template_version'] ?? 'snapshot (unversioned)') ?></span></li>
            <li>License price basis: <span class="fm-money"><?= esc(money_fmt($licensePrice ?? \Common\Money\Money::zero('USD'))) ?></span></li>
        </ul>
        <p class="fm-mono fm-receipt__hash"><?= esc($hash) ?></p>
        <p class="fm-muted">Grade note: this is a reproducible digest (no PKI signature, no tamper-proof
            claim against forged documents) — it verifies this receipt against the order record and the
            purchased terms version stored by FontMarket.</p>
    </div>

    <div class="fm-actions">
        <a class="fm-btn fm-btn--ghost" href="<?= esc(route_to('library-detail', (int) ($entitlement['id'] ?? 0))) ?>">Back to license detail</a>
        <a class="fm-btn fm-btn--ghost" href="/account/library">Back to library</a>
    </div>
</section>
<?= $this->endSection() ?>
