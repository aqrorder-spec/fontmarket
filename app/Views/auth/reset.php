<?= $this->extend('layouts/public') ?>

<?php
/**
 * Reset-password view (AUTH-002). ViewModel-only data: $title, $token,
 * $email, $errors. Token + email arrive from the reset link and are posted
 * back through hidden inputs — echoed ESCAPED only, never interpreted.
 *
 * @var string $title
 * @var string $token
 * @var string $email
 * @var array<string, string> $errors
 */
?>
<?= $this->section('content') ?>
<div class="fm-auth">
    <h1>Choose a new password</h1>

    <?php if (session('error') !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if (session('message') !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <ul class="fm-errors" role="alert">
            <?php foreach ($errors as $message): ?>
                <li><?= esc($message) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <form method="post" action="<?= esc(route_to('auth-reset-action')) ?>">
        <?= csrf_input() ?>

        <input type="hidden" name="token" value="<?= esc($token) ?>">
        <input type="hidden" name="email" value="<?= esc($email) ?>">

        <label for="password">New password</label>
        <input type="password" id="password" name="password" required
               autocomplete="new-password" minlength="10" maxlength="255" autofocus>

        <label for="password_confirm">Confirm new password</label>
        <input type="password" id="password_confirm" name="password_confirm" required
               autocomplete="new-password" maxlength="255">

        <button type="submit" class="fm-btn fm-btn--primary">Change password</button>
    </form>

    <p class="fm-muted">
        <a href="<?= esc(route_to('auth-forgot')) ?>">Request a new reset link</a>
    </p>
</div>
<?= $this->endSection() ?>
