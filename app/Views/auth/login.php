<?= $this->extend('layouts/public') ?>

<?php
/**
 * Sign-in view (AUTH-001). ViewModel-only data: $title, $errors (list of
 * field => message). No queries, no permission logic (PRD §27.3).
 *
 * @var string $title
 * @var array<string, string> $errors
 */
?>
<?= $this->section('content') ?>
<div class="fm-auth">
    <h1>Sign in</h1>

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

    <form method="post" action="<?= esc(route_to('auth-login-action')) ?>">
        <?= csrf_input() ?>

        <label for="email">Email</label>
        <input type="email" id="email" name="email" value="<?= old('email') ?>" required
               autocomplete="email" maxlength="254" autofocus>

        <label for="password">Password</label>
        <input type="password" id="password" name="password" required
               autocomplete="current-password" maxlength="255">

        <button type="submit" class="fm-btn fm-btn--primary">Sign in</button>
    </form>

    <p class="fm-muted">
        No account yet?
        <a href="<?= esc(route_to('auth-register')) ?>">Create one</a> ·
        <a href="<?= esc(route_to('auth-forgot')) ?>">Forgot your password?</a>
    </p>
</div>
<?= $this->endSection() ?>
