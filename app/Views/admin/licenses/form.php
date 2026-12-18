<?php declare(strict_types=1);
/**
 * Admin: license template create/edit form (LIC-001).
 *
 * ViewModel-only (PRD §27.3/27.6). States: validation errors per field,
 * disabled actions when the actor cannot manage templates. esc() on all
 * dynamic output; CSRF token in the POST form.
 *
 * @var string $title
 * @var bool   $canManageLicenses
 * @var string|null $notice
 * @var string|null $noticeError
 * @var array<string, string|bool> $form
 * @var array<string, string> $errors
 * @var string $action
 * @var int|null $templateId
 * @var string $submitLabel
 * @var list<array{field: string, label: string}> $limitFields
 */
$title             = $title ?? 'License template';
$canManageLicenses = $canManageLicenses ?? false;
$notice            = $notice ?? null;
$noticeError       = $noticeError ?? null;
$form              = $form ?? [];
$errors            = $errors ?? [];
$action            = $action ?? 'admin/licenses/store';
$templateId        = $templateId ?? null;
$submitLabel       = $submitLabel ?? 'Save';
$limitFields       = $limitFields ?? [];
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1><?= $templateId === null ? 'New license template' : 'Edit license template' ?></h1>

    <?php if ($notice !== null): ?>
        <div class="fm-flash fm-flash--success" role="status"><?= esc($notice) ?></div>
    <?php endif; ?>
    <?php if ($noticeError !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc($noticeError) ?></div>
    <?php endif; ?>

    <?php if (! $canManageLicenses): ?>
        <div class="fm-empty" role="alert">
            <h2 class="fm-admin__denied">Permission denied</h2>
            <p class="fm-muted">You cannot submit changes to platform license templates.</p>
        </div>
    <?php else: ?>
        <form class="fm-form" method="post" action="<?= esc($action) ?>">
            <?= csrf_input() ?>

            <div class="fm-form__row">
                <label for="name">Name</label>
                <input id="name" type="text" name="name" maxlength="191" required
                       value="<?= esc((string) ($form['name'] ?? '')) ?>">
                <?php if (isset($errors['name'])): ?>
                    <p class="fm-form__error" role="alert"><?= esc($errors['name']) ?></p>
                <?php endif; ?>
            </div>

            <div class="fm-form__row">
                <label for="slug">Slug (url-safe, unique)</label>
                <input id="slug" type="text" name="slug" maxlength="191" required
                       value="<?= esc((string) ($form['slug'] ?? '')) ?>">
                <?php if (isset($errors['slug'])): ?>
                    <p class="fm-form__error" role="alert"><?= esc($errors['slug']) ?></p>
                <?php endif; ?>
            </div>

            <div class="fm-form__row">
                <label for="description">Description</label>
                <textarea id="description" name="description" rows="4"
                          maxlength="2000"><?= esc((string) ($form['description'] ?? '')) ?></textarea>
                <?php if (isset($errors['description'])): ?>
                    <p class="fm-form__error" role="alert"><?= esc($errors['description']) ?></p>
                <?php endif; ?>
            </div>

            <fieldset class="fm-form__fieldset">
                <legend>Usage limits (optional — empty means not set; semantics TBD, DEC-013)</legend>
                <?php foreach ($limitFields as $field): ?>
                    <div class="fm-form__row">
                        <label for="<?= esc($field['field']) ?>"><?= esc($field['label']) ?> limit</label>
                        <input id="<?= esc($field['field']) ?>" type="number" min="0" step="1" inputmode="numeric"
                               name="<?= esc($field['field']) ?>"
                               value="<?= esc((string) ($form[$field['field']] ?? '')) ?>">
                        <?php if (isset($errors[$field['field']])): ?>
                            <p class="fm-form__error" role="alert"><?= esc($errors[$field['field']]) ?></p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </fieldset>

            <?php if ($templateId === null): ?>
                <div class="fm-form__row fm-form__row--check">
                    <label for="is_active">
                        <input id="is_active" type="checkbox" name="is_active" value="1"
                            <?= ($form['is_active'] ?? true) ? 'checked' : '' ?>>
                        Active (immediately usable once products reference it in part 2)
                    </label>
                </div>
            <?php else: ?>
                <p class="fm-muted">Active state is managed via the deactivate action only.</p>
            <?php endif; ?>

            <div class="fm-form__row">
                <button type="submit" class="fm-btn fm-btn--primary"><?= esc($submitLabel) ?></button>
                <a class="fm-btn fm-btn--ghost" href="/admin/licenses">Back to list</a>
            </div>
        </form>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
