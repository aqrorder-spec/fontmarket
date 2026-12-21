<?php declare(strict_types=1);
/**
 * Shared coupon rule form fields (PRD §6.10) — included by
 * admin/promotions/coupons.php for BOTH the create form (no $coupon)
 * and the per-row edit form ($coupon row from the ViewModel).
 *
 * esc() on every dynamic output; plain POST fields (validated and
 * re-validated server-side by the commands — nothing here is trusted).
 *
 * @var array<string, mixed>|null $coupon
 */
$coupon = $coupon ?? null;

$code        = (string) ($coupon['code'] ?? '');
$dtype       = (string) ($coupon['discount_type'] ?? 'percentage');
$dvalue      = (string) ($coupon['discount_value'] ?? '');
$globalLimit = (string) ($coupon['usage_limit_global'] ?? '');
$userLimit   = (string) ($coupon['usage_limit_per_user'] ?? '');
$minCart     = (string) ($coupon['min_cart_amount_minor'] ?? '');
$templates   = is_array($coupon['eligible_template_ids'] ?? null)
    ? implode(',', array_map('strval', $coupon['eligible_template_ids']))
    : '';
$starts      = (string) ($coupon['starts_at'] ?? '');
$ends        = (string) ($coupon['ends_at'] ?? '');
?>
<fieldset class="fm-form">
    <legend>Coupon rules</legend>

    <p>
        <label for="coupon-code">Code</label>
        <input id="coupon-code" type="text" name="code" value="<?= esc($code) ?>"
               maxlength="32" placeholder="SAVE20" required>
        <span class="fm-muted">Uppercase letters, digits, dashes.</span>
    </p>

    <p>
        <label for="coupon-type">Discount type</label>
        <select id="coupon-type" name="discount_type">
            <option value="percentage" <?= $dtype === 'percentage' ? 'selected' : '' ?>>Percentage (points)</option>
            <option value="fixed" <?= $dtype === 'fixed' ? 'selected' : '' ?>>Fixed amount (minor units)</option>
        </select>
    </p>

    <p>
        <label for="coupon-value">Discount value</label>
        <input id="coupon-value" type="number" name="discount_value" value="<?= esc($dvalue) ?>"
               min="1" required>
        <span class="fm-muted">Percent points (1–100) or minor units when fixed.</span>
    </p>

    <p>
        <label for="coupon-global">Usage limit (global)</label>
        <input id="coupon-global" type="number" name="usage_limit_global" value="<?= esc($globalLimit) ?>"
               min="1" placeholder="unlimited">
    </p>

    <p>
        <label for="coupon-user">Usage limit (per user)</label>
        <input id="coupon-user" type="number" name="usage_limit_per_user" value="<?= esc($userLimit) ?>"
               min="1" placeholder="unlimited">
    </p>

    <p>
        <label for="coupon-min">Minimum cart (minor units)</label>
        <input id="coupon-min" type="number" name="min_cart_amount" value="<?= esc($minCart) ?>"
               min="1" placeholder="none">
    </p>

    <p>
        <label for="coupon-templates">Eligible license template ids</label>
        <input id="coupon-templates" type="text" name="eligible_template_ids" value="<?= esc($templates) ?>"
               placeholder="all (comma-separated ids otherwise)">
    </p>

    <p>
        <label for="coupon-starts">Window start</label>
        <input id="coupon-starts" type="text" name="starts_at" value="<?= esc($starts) ?>"
               placeholder="YYYY-MM-DD HH:MM:SS (open)">
    </p>

    <p>
        <label for="coupon-ends">Window end</label>
        <input id="coupon-ends" type="text" name="ends_at" value="<?= esc($ends) ?>"
               placeholder="YYYY-MM-DD HH:MM:SS (open)">
    </p>
</fieldset>
