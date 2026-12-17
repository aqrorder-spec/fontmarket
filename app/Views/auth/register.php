<?= $this->extend('layouts/public') ?>

<?php
/**
 * Registration view (AUTH-001). ViewModel-only data: $title, $errors.
 * No queries / permission logic in the render path (PRD §27.3).
 *
 * @var string $title
 * @var array<string, string> $errors
 */
?>
<?= $this->section('content') ?>
<div class="fm-auth">
    <h1>Create your account</h1>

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

    <form method="post" action="<?= esc(route_to('auth-register-action')) ?>">
        <?= csrf_input() ?>

        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= old('email') ?>" required
               autocomplete="email" maxlength="254" autofocus>

        <label for="username">Username</label>
        <input type="text" id="username" name="username" value="<?= old('username') ?>" required
               autocomplete="username" maxlength="100" minlength="3">

        <label for="password">Password</label>
        <input type="password" id="password" name="password" required
               autocomplete="new-password" minlength="10" maxlength="255">

        <label for="password_confirm">Confirm password</label>
        <input type="password" id="password_confirm" name="password_confirm" required
               autocomplete="new-password" maxlength="255">

        <button type="submit" class="fm-btn fm-btn--primary">Create account</button>
    </form>

    <p class="fm-muted">
        Already registered? <a href="<?= esc(route_to('auth-login')) ?>">Sign in</a>
    </p>
</div>
<?= $this->endSection() ?>
