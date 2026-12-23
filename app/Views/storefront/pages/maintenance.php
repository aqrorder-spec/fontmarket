<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<div class="fm-empty fm-maintenance" role="alert">
    <h1 style="margin:0 0 8px;font-size:1.2rem">Maintenance in progress</h1>
    <p style="margin:0"><?= esc($retryHint ?? 'The marketplace is briefly unavailable while we perform maintenance. Please check back soon.') ?></p>
    <p style="margin:12px 0 0"><a class="fm-btn fm-btn--ghost" href="/auth/login">Sign in to your account</a></p>
</div>
<?= $this->endSection() ?>
