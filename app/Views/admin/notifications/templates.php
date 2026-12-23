<?php declare(strict_types=1); ?>

<?php
// ---------------------------------------------------------------------------
// Admin notification templates (PRD §6.13 NOT) — ViewModel-only surface.
// Every dynamic value below is escaped with esc(); the preview block renders
// SAMPLE values (canned, never real event data) and is marked as SAMPLE.
//
// Expected view data (TemplatesController::viewModelBase()):
//   $title, $canManageTemplates, $permissionDenied, $notice, $noticeError,
//   $templates (list of rows), $preview (?array{key, subject, bodyHtml}),
//   $form (array<string, string|bool>), $errors (array<string, string>)
// ---------------------------------------------------------------------------
?>

<h1><?= esc($title ?? 'Notification templates') ?></h1>

<?php if (! empty($notice)) : ?>
    <p class="fm-flash fm-flash--notice"><?= esc($notice) ?></p>
<?php endif; ?>

<?php if (! empty($noticeError)) : ?>
    <p class="fm-flash fm-flash--error"><?= esc($noticeError) ?></p>
<?php endif; ?>

<?php if ($permissionDenied ?? false) : ?>

    <p class="fm-denied">Permission denied — NOTIFICATION_TEMPLATES_MANAGE is required to manage notification templates.</p>

<?php else : ?>

    <section class="fm-panel">
        <h2>Saved templates (latest version per key)</h2>

        <?php if (($templates ?? []) === []) : ?>
            <p>No templates saved yet — the module ships without template content; the neutral
                code fallback renders emails until content is added here.</p>
        <?php else : ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Key</th>
                    <th scope="col">Name</th>
                    <th scope="col">Subject</th>
                    <th scope="col">Version</th>
                    <th scope="col">Active</th>
                    <th scope="col">Updated</th>
                    <th scope="col">Preview</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($templates as $template) : ?>
                    <tr>
                        <td><code><?= esc($template['template_key']) ?></code></td>
                        <td><?= esc($template['name']) ?></td>
                        <td><?= esc(mb_substr((string) $template['subject'], 0, 80)) ?></td>
                        <td><?= esc((string) $template['version']) ?></td>
                        <td><?= ($template['is_active'] ?? 0) ? 'yes' : 'no' ?></td>
                        <td><?= esc($template['updated_at'] ?? '') ?></td>
                        <td><a href="<?= esc(site_url('admin/notifications/templates?preview=' . urlencode((string) $template['template_key']))) ?>">SAMPLE</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <?php if (($preview ?? null) !== null) : ?>
        <section class="fm-panel fm-panel--sample">
            <h2>Sample preview — <?= esc($preview['key']) ?></h2>

            <p class="fm-sample-note"><strong>SAMPLE PREVIEW</strong> — rendered with canned sample
                values, not real event data. No email is sent from this screen.</p>

            <dl>
                <dt>Subject</dt>
                <dd><?= esc($preview['subject']) ?></dd>
            </dl>

            <p>Body (rendered preview — sandboxed, scripts can never run):</p>
            <?php /* NOT-002 (wave 4): the body rides a SANDBOXED iframe —
                   sandbox with NO allow-scripts and NO allow-same-origin
                   means the visual preview is preserved while script
                   execution against the admin session is structurally
                   impossible; the srcdoc value is fully attribute-escaped. */ ?>
            <iframe class="fm-sample-frame" sandbox srcdoc="<?= esc($preview['bodyHtml']) ?>" title="Template body preview"></iframe>

            <p>Body (HTML source):</p>
            <pre class="fm-sample-source"><?= esc($preview['bodyHtml']) ?></pre>
        </section>
    <?php endif; ?>

    <section class="fm-panel">
        <h2>Save a template (new version on update)</h2>

        <?php if (($errors ?? []) !== []) : ?>
            <ul class="fm-form__error">
                <?php foreach ($errors as $field => $message) : ?>
                    <li><?= esc($field) ?>: <?= esc($message) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <form class="fm-form" method="post" action="<?= esc(site_url('admin/notifications/templates')) ?>">
            <?= csrf_field() ?>

            <label for="template_key">Template key</label>
            <input type="text" id="template_key" name="template_key"
                   value="<?= esc($form['template_key'] ?? '') ?>" required>

            <label for="name">Name</label>
            <input type="text" id="name" name="name"
                   value="<?= esc($form['name'] ?? '') ?>" required>

            <label for="subject">Subject</label>
            <input type="text" id="subject" name="subject"
                   value="<?= esc($form['subject'] ?? '') ?>" required>
            <p class="fm-form__hint">Tokens like {order_id} are replaced from the event payload.</p>

            <label for="body_html">Body (HTML)</label>
            <textarea id="body_html" name="body_html" rows="8" required><?= esc($form['body_html'] ?? '') ?></textarea>
            <p class="fm-form__hint">Tokens like {event_name}, {aggregate_id} and payload keys
                ({order_id}, {buyer_id}, …) are replaced when the email is composed.</p>

            <label>
                <input type="checkbox" name="is_active" value="1"
                    <?= ($form['is_active'] ?? true) ? 'checked' : '' ?>>
                Active (inactive keys fall back to the neutral placeholder)
            </label>

            <button type="submit">Save template</button>
        </form>
    </section>

<?php endif; ?>
