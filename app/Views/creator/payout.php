<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-form fm-form--narrow">
    <h1>Payout profile</h1>
    <p class="fm-muted">Where your earnings should be sent.</p>

    <?php if ($success !== null): ?>
        <div class="fm-alert fm-alert--success" role="status">
            <?= esc($success) ?>
        </div>
    <?php endif; ?>

    <?php if (! empty($errors)): ?>
        <div class="fm-alert fm-alert--error" role="alert">
            <p><strong>Please fix the following:</strong></p>
            <ul>
                <?php foreach ($errors as $field => $message): ?>
                    <li><?= esc($field) ?>: <?= esc($message) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($hasSaved): ?>
        <div class="fm-alert fm-alert--info" role="status">
            <p><strong>A payout profile is saved.</strong></p>
            <p class="fm-muted">For security, saved account values are never displayed.
               Re-enter your details only when something has changed.</p>
        </div>
    <?php else: ?>
        <div class="fm-alert fm-alert--info" role="note">
            <p>No payout profile saved yet.</p>
        </div>
    <?php endif; ?>

    <form method="post" action="/creator/payout" class="fm-form__body" autocomplete="off">
        <?= csrf_input() ?>

        <label for="payout_method">Payout method</label>
        <input type="text" id="payout_method" name="payout_method"
               value="" maxlength="64" required>
        <p class="fm-muted">Available payout methods are provider-dependent (to be defined).</p>

        <label for="account_holder">Account holder name</label>
        <input type="text" id="account_holder" name="account_holder"
               value="" maxlength="255" required>

        <label for="account_number">Account number</label>
        <input type="text" id="account_number" name="account_number"
               value="" maxlength="64" required>

        <label for="routing_code">Provider routing code (optional)</label>
        <input type="text" id="routing_code" name="routing_code"
               value="" maxlength="64">

        <label for="current_password">Current password</label>
        <input type="password" id="current_password" name="current_password"
               value="" maxlength="255" required autocomplete="current-password">
        <p class="fm-muted">Re-enter your current password to confirm the change.</p>

        <button type="submit" class="fm-btn fm-btn--primary">
            <?= $hasSaved ? 'Update payout profile' : 'Save payout profile' ?>
        </button>
    </form>

    <p class="fm-muted">Sensitive fields are encrypted at rest (CRT-005) and never appear in logs.</p>
</section>
<?= $this->endSection() ?>
