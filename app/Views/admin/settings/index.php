<?php declare(strict_types=1);
/**
 * Admin: marketplace runtime settings form (PRD §6.14 SET tail, §13.2).
 *
 * ViewModel-only (PRD §27.3/27.6): renders the rows handed over by
 * SettingsAdminQuery (current values + SettingsCatalog definitions), flash
 * notices, and TBD markers for every default. esc() on all dynamic output;
 * csrf_input() in the POST form. No service calls, no permission math.
 *
 * @var string $title
 * @var bool   $canManage
 * @var bool   $permissionDenied
 * @var string|null $notice
 * @var string|null $noticeError
 * @var string $action
 * @var list<array<string, mixed>> $fields
 * @var array<string, string> $errors
 */
$title             = $title ?? 'Marketplace settings';
$canManage         = $canManage ?? false;
$permissionDenied  = $permissionDenied ?? false;
$notice            = $notice ?? null;
$noticeError       = $noticeError ?? null;
$action            = $action ?? 'admin/settings';
$fields            = $fields ?? [];
$errors            = $errors ?? [];
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1><?= esc($title) ?></h1>

    <?php if ($notice !== null): ?>
        <div class="fm-flash fm-flash--success" role="status"><?= esc($notice) ?></div>
    <?php endif; ?>
    <?php if ($noticeError !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc($noticeError) ?></div>
    <?php endif; ?>

    <?php if (! $canManage || $permissionDenied): ?>
        <div class="fm-empty" role="alert">
            <h2 class="fm-admin__denied">Permission denied</h2>
            <p class="fm-muted">ADMIN_SETTINGS_MANAGE is required to manage marketplace settings.</p>
        </div>
    <?php else: ?>
        <p class="fm-muted">
            Business values only — secrets (API keys, AWS credentials, webhook secrets) stay in the
            environment and can never be edited here (PRD §13.1). Every change is audited with actor,
            old/new value and the reason (alasan) you provide.
        </p>

        <form class="fm-form" method="post" action="<?= esc(site_url($action)) ?>">
            <?= csrf_input() ?>

            <?php foreach ($fields as $field): ?>
                <?php
                $key        = (string) $field['key'];
                $type        = (string) $field['type'];
                $formValue  = (string) ($field['form_value'] ?? '');
                $options     = $field['options'] ?? null;
                $min         = $field['min'] ?? null;
                $max         = $field['max'] ?? null;
                ?>
                <div class="fm-form__row">
                    <label for="<?= esc($key) ?>"><?= esc((string) $field['label']) ?></label>

                    <?php if ($field['is_bool'] ?? false): ?>
                        <label>
                            <input id="<?= esc($key) ?>" type="checkbox" name="<?= esc($key) ?>" value="1"
                                <?= $formValue === '1' ? 'checked' : '' ?>>
                            Enabled
                        </label>

                    <?php elseif ($type === 'decimal'): ?>
                        <input id="<?= esc($key) ?>" type="number" step="0.01" inputmode="decimal"
                               min="<?= esc((string) ($min ?? 0)) ?>" max="<?= esc((string) ($max ?? 100)) ?>"
                               name="<?= esc($key) ?>" value="<?= esc($formValue) ?>">
                        <p class="fm-form__hint">Percent (0–100). Empty means the platform fee is OFF — TBD DEC-010.</p>

                    <?php elseif ($type === 'int'): ?>
                        <input id="<?= esc($key) ?>" type="number" step="1" inputmode="numeric"
                               min="<?= esc((string) ($min ?? 0)) ?>"
                            <?= $max !== null ? 'max="' . esc((string) $max) . '"' : '' ?>
                               name="<?= esc($key) ?>" value="<?= esc($formValue) ?>">
                        <p class="fm-form__hint">Bounds: <?= esc((string) ($min ?? 0)) ?>–<?= esc((string) ($max ?? 'unbounded')) ?>.</p>

                    <?php elseif ($type === 'array'): ?>
                        <input id="<?= esc($key) ?>" type="text" maxlength="255"
                               name="<?= esc($key) ?>" value="<?= esc($formValue) ?>">
                        <p class="fm-form__hint">Comma-separated provider ids, e.g. "fake" — TBD DEC-006.</p>

                    <?php elseif ($options !== null): ?>
                        <select id="<?= esc($key) ?>" name="<?= esc($key) ?>">
                            <?php foreach ($options as $option): ?>
                                <option value="<?= esc((string) $option) ?>"
                                    <?= $formValue === (string) $option ? 'selected' : '' ?>>
                                    <?= esc((string) $option) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>

                    <?php else: ?>
                        <input id="<?= esc($key) ?>" type="text" maxlength="191"
                               name="<?= esc($key) ?>" value="<?= esc($formValue) ?>">
                    <?php endif; ?>

                    <p class="fm-form__hint"><?= esc((string) $field['description']) ?></p>
                    <p class="fm-form__hint"><code><?= esc((string) $field['qualified_key']) ?></code>
                        — default TBD marker: <?= esc((string) ($field['tbd'] ?? '')) ?></p>

                    <?php if (isset($errors[$key])): ?>
                        <p class="fm-form__error" role="alert"><?= esc($errors[$key]) ?></p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <div class="fm-form__row">
                <label for="reason">Reason (audit trail)</label>
                <input id="reason" type="text" name="reason" maxlength="500" required>
                <p class="fm-form__hint">Mandatory alasan — recorded on the audit row of every changed key.</p>
            </div>

            <div class="fm-form__row">
                <button type="submit" class="fm-btn fm-btn--primary">Save marketplace settings</button>
            </div>
        </form>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
