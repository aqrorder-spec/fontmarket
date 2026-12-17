<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<div class="fm-empty" role="alert">
    <h1 style="margin:0 0 8px;font-size:1.2rem">Page not found</h1>
    <p style="margin:0">The page you requested does not exist or is no longer available.</p>
    <p style="margin:12px 0 0"><a class="fm-btn fm-btn--ghost" href="/">Back to the catalog</a></p>
</div>
<?= $this->endSection() ?>
