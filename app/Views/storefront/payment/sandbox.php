<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-payment-sandbox">
    <header>
        <h1>Payment sandbox</h1>
        <p class="fm-muted">SANDBOX page — fake-provider hosted-page stand-in; not a production payment surface.</p>
    </header>

    <?php if (! empty($sandboxError)): ?>
        <div class="fm-empty" role="alert">
            <p><?= esc($sandboxError) ?></p>
        </div>
    <?php elseif (! empty($session)): ?>
        <div class="fm-payment-sandbox__details">
            <h2>Order <?= esc($session['order_number']) ?></h2>
            <p>Amount: <?= esc($session['currency']) ?> <?= esc(number_format($session['amount_minor'] / 100, 2)) ?></p>
        </div>
        <div class="fm-payment-sandbox__actions">
            <form method="post" action="/webhooks/fake/pay-sandbox-trigger">
                <input type="hidden" name="ref" value="<?= esc($session['reference']) ?>">
                <button type="submit" name="outcome" value="succeed">Simulate success</button>
                <button type="submit" name="outcome" value="fail">Simulate failure</button>
            </form>
        </div>
    <?php else: ?>
        <div class="fm-empty" role="note">
            <p>No sandbox payment session. Open this page from a payment redirect link.</p>
        </div>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
