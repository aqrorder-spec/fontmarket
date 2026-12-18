<?= $this->extend('layouts/public') ?>

<?php
/**
 * Forgot-password view (AUTH-001/AUTH-002). ViewModel-only data:
 * $title, $errors. The controller responds generically for every email
 * (no user enumeration); no token material is ever rendered here.
 *
 * @var string $title
 * @var array<string, string> $errors
 */
?>
<?= $this->section('content') ?>
<div class="fm-auth">
    <h1>Reset your password</h1>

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

    <form method="post" action="<?= esc(route_to('auth-forgot-action')) ?>">
        <?= csrf_input() ?>

        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= old('email') ?>" required
               autocomplete="email" maxlength="254" autofocus>

        <button type="submit" class="fm-btn fm-btn--primary">Send reset link</button>
    </form>

    <p class="fm-muted">
        Remembered it? <a href="<?= esc(route_to('auth-login')) ?>">Back to sign in</a>
    </p>
</div>
<?= $this->endSection() ?>
