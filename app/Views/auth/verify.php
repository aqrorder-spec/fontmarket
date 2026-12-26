<?= $this->extend('layouts/public') ?>

<?php
/**
 * Email-verification confirmation view (AUTH-002, FM-ST-04). ViewModel-only
 * data: $title, $token. The GET is side-effect-free: the emailed link may
 * be prefetched/scanned without consuming the one-time token — only this
 * form's deliberate POST consumes it. Token is echoed ESCAPED only, never
 * interpreted; the page never reveals token validity (AUTH-001 style: an
 * empty token renders the generic wording, identical to the POST's
 * rejection message).
 *
 * @var string $title
 * @var string $token
 */
?>
<?= $this->section('content') ?>
<div class="fm-auth">
    <h1><?= esc($title) ?></h1>

    <?php if (session('error') !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if (session('message') !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>

    <?php if ($token === ''): ?>
        <p class="fm-muted">This verification link is invalid or has expired. Please request a new one.</p>
    <?php else: ?>
        <p>Confirm that this is your email address to finish verifying your account.</p>

        <form method="post" action="<?= esc(route_to('auth-verify-action')) ?>">
            <?= csrf_input() ?>

            <input type="hidden" name="token" value="<?= esc($token) ?>">

            <button type="submit" class="fm-btn fm-btn--primary">Verify email address</button>
        </form>

        <p class="fm-muted">The link expires soon and can be used only once.</p>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
