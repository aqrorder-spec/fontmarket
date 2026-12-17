<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-form fm-form--narrow">
    <h1>Become a creator</h1>
    <p class="fm-muted">Apply to open your foundry store on FontMarket.</p>

    <?php if ($success !== null): ?>
        <div class="fm-alert fm-alert--success" role="status">
            <?= esc($success) ?>
        </div>
    <?php endif; ?>

    <?php if ($duplicate): ?>
        <div class="fm-alert fm-alert--error" role="alert">
            <?= esc($duplicateReason !== '' ? $duplicateReason : 'You already have a creator application in progress.') ?>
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

    <?php if ($application !== null): ?>
        <div class="fm-alert fm-alert--info" role="status">
            <p>Your current application status: <strong><?= esc($statusLabel) ?></strong></p>
            <?php if (! empty($application['submitted_at'])): ?>
                <p class="fm-muted">Submitted on <?= esc($application['submitted_at']) ?> (UTC).</p>
            <?php endif; ?>
            <?php if (! empty($application['decision_note'])): ?>
                <p>Reviewer note: <?= esc($application['decision_note']) ?></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($application === null || $application['status'] === 'rejected'): ?>
        <form method="post" action="/creator/apply" class="fm-form__body">
            <?= csrf_input() ?>

            <label for="display_name">Creator / foundry name</label>
            <input type="text" id="display_name" name="display_name"
                   value="<?= esc(old('display_name')) ?>" maxlength="120" required>

            <label for="portfolio_url">Portfolio URL (optional)</label>
            <input type="url" id="portfolio_url" name="portfolio_url"
                   value="<?= esc(old('portfolio_url')) ?>" maxlength="255">

            <label for="motivation">Why do you want to join? (optional)</label>
            <textarea id="motivation" name="motivation" rows="6" maxlength="2000"><?= esc(old('motivation')) ?></textarea>

            <button type="submit" class="fm-btn fm-btn--primary">Submit application</button>
        </form>
    <?php else: ?>
        <div class="fm-empty" role="note">
            <p>Your application is with our review team — you cannot submit another one right now.</p>
        </div>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
