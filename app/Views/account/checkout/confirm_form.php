<?php declare(strict_types=1); ?>

<?php
/**
 * Checkout confirm form partial (CHK-002/CHK-003; PRD §6.5) — included by
 * account/checkout/session.php while the session is actionable. The form
 * posts the session ref ONLY (from the enclosing view's data); the
 * browser sends NO price, NO total, NO identity — the server re-prices
 * the order live at confirmation (ViewModel-only data, PRD §27.3).
 *
 * @var array<string, mixed> $session row from CheckoutController::viewModelFor()
 */
?>
<?php
/** @var array<string, mixed> $session */
$ref = (string) $session['session_ref'];
?>
<form method="post" action="<?= esc(route_to('checkout-confirm', $ref)) ?>" class="fm-checkout__confirm">
    <?= csrf_input() ?>
    <button type="submit" class="fm-btn fm-btn--primary">Confirm and pay</button>
    <p class="fm-muted">
        Confirming places your order and takes you to the payment page.
        Prices are re-validated against the live catalog first.
    </p>
</form>
