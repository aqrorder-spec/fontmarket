<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-form fm-form--narrow">
    <h1>Your store profile</h1>
    <p class="fm-muted">This is how buyers will see your creator store.</p>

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

    <?php if ($slugError !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert">
            <?= esc($slugError) ?>
        </div>
    <?php endif; ?>

    <?php if (! $hasApplication): ?>
        <div class="fm-alert fm-alert--info" role="note">
            <p>You can draft your store profile now — it only becomes publicly visible
               after your creator application is approved.</p>
        </div>
    <?php endif; ?>

    <form method="post" action="/creator/store" class="fm-form__body">
        <?= csrf_input() ?>

        <label for="slug">Store slug</label>
        <input type="text" id="slug" name="slug"
               value="<?= esc(old('slug', $store['slug'] ?? '')) ?>" maxlength="120" required>
        <p class="fm-muted">Lowercase letters, digits, and dashes. Your public page:
           /creators/<?= esc(old('slug', $store['slug'] ?? '')) ?></p>

        <label for="display_name">Store display name</label>
        <input type="text" id="display_name" name="display_name"
               value="<?= esc(old('display_name', $store['display_name'] ?? '')) ?>" maxlength="120" required>

        <label for="tagline">Tagline (optional)</label>
        <input type="text" id="tagline" name="tagline"
               value="<?= esc(old('tagline', $store['tagline'] ?? '')) ?>" maxlength="160">

        <label for="bio">Store description (optional)</label>
        <textarea id="bio" name="bio" rows="6"><?= esc(old('bio', $store['bio'] ?? '')) ?></textarea>

        <button type="submit" class="fm-btn fm-btn--primary">
            <?= $store === null ? 'Create store profile' : 'Save changes' ?>
        </button>
    </form>

    <?php if ($store !== null): ?>
        <p class="fm-muted">Store created on <?= esc($store['created_at'] ?? '') ?> ·
           last updated <?= esc($store['updated_at'] ?? '') ?></p>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
