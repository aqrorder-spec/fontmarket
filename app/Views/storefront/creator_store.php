<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-creator-store">
    <header class="fm-creator-store__header">
        <h1><?= esc($profile['display_name']) ?></h1>
        <?php if (! empty($profile['tagline'])): ?>
            <p class="fm-muted"><?= esc($profile['tagline']) ?></p>
        <?php endif; ?>
    </header>

    <?php if (! empty($profile['bio'])): ?>
        <div class="fm-creator-store__bio">
            <h2>About this creator</h2>
            <p><?= nl2br(esc($profile['bio'])) ?></p>
        </div>
    <?php else: ?>
        <div class="fm-empty" role="note">
            <p>This creator has not added a store description yet.</p>
        </div>
    <?php endif; ?>

    <div class="fm-creator-store__catalog">
        <h2>Products</h2>
        <div class="fm-empty" role="note">
            <p>Published products from this creator will appear here once the catalog module launches.</p>
        </div>
    </div>
</section>
<?= $this->endSection() ?>
