<?php declare(strict_types=1);
/**
 * Creator area: upload workspace (STR-002..STR-007).
 *
 * ViewModel-only (PRD §27.3): session progress rows + a fresh intent form.
 * The client filename is display metadata only — it never becomes part of
 * any storage key (STR-002). esc() everywhere; states rendered:
 * success/error flash, permission-denied, empty-sessions, per-session
 * complete form. S3-M02: the complete form is progressively enhanced with
 * the direct presigned-PUT flow (the capability endpoint answers the
 * proxied fallback when the storage adapter cannot presign — then the
 * multipart submit stays the only path; the presigned URL is used
 * in-flight and never persisted).
 *
 * @var string $title
 * @var bool   $permissionDenied
 * @var string|null $success
 * @var list<array<string, mixed>> $errors
 * @var list<array<string, mixed>> $sessions
 * @var list<array<string, mixed>> $recentVersions
 * @var list<string> $assetClasses
 * @var list<string> $kinds
 * @var list<string> $allowedFormats
 * @var int    $maxUploadMb
 */
$title          = $title ?? 'Upload assets';
$permissionDenied = $permissionDenied ?? false;
$success        = $success ?? null;
$errors         = $errors ?? [];
$sessions       = $sessions ?? [];
$recentVersions = $recentVersions ?? [];
$assetClasses   = $assetClasses ?? [];
$kinds          = $kinds ?? [];
$allowedFormats = $allowedFormats ?? [];
$maxUploadMb    = $maxUploadMb ?? 256;
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-section">
    <h1>Upload assets</h1>
    <p class="fm-muted">
        Start an upload session, then send the file bytes. Every file is quarantined and inspected
        before it can be used — only validated files become ready.
    </p>

    <?php if ($success !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc($success) ?></div>
    <?php endif; ?>

    <?php if ($errors !== []): ?>
        <div class="fm-alert fm-alert--error" role="alert">
            <ul>
                <?php foreach ($errors as $error): ?>
                    <li><?= esc((string) $error) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <?php if ($permissionDenied): ?>
        <div class="fm-empty" role="alert">
            <h2 class="fm-empty__title">Permission denied</h2>
            <p class="fm-muted">You need the creator upload permission (assets.upload) to upload assets.</p>
        </div>
    <?php else: ?>

        <h2>Active upload sessions</h2>
        <?php if ($sessions === []): ?>
            <div class="fm-empty" role="status">
                <p>No upload sessions in progress. Start one below.</p>
            </div>
        <?php else: ?>
            <?php foreach ($sessions as $session): ?>
                <article class="fm-card">
                    <h3>Session #<?= esc((string) ($session['id'] ?? 0)) ?>
                        — <span class="fm-badge fm-badge--muted"><?= esc((string) ($session['status_label'] ?? ($session['status'] ?? ''))) ?></span></h3>
                    <p class="fm-muted">
                        <?= esc((string) ($session['asset_class'] ?? '')) ?> ·
                        <?= esc((string) ($session['kind'] ?? '')) ?><?php if (($session['original_filename'] ?? null) !== null): ?> · declared as <?= esc((string) $session['original_filename']) ?><?php endif; ?>
                    </p>
                    <?php if (($session['outcome_reason'] ?? null) !== null): ?>
                        <p class="fm-alert fm-alert--error" role="alert"><?= esc((string) $session['outcome_reason']) ?></p>
                    <?php endif; ?>
                    <p class="fm-muted">Session expires at <?= esc((string) ($session['expires_at'] ?? '')) ?> (UTC). Incomplete sessions are cleaned up automatically.</p>

                    <?php $status = (string) ($session['status'] ?? ''); ?>
                    <?php if (in_array($status, ['initiated', 'uploading'], true)): ?>
                        <form class="fm-form__body" method="post" action="/creator/assets/sessions/<?= esc((string) ($session['id'] ?? 0)) ?>/complete" enctype="multipart/form-data" data-complete-session="<?= esc((string) ($session['id'] ?? 0)) ?>">
                            <?= csrf_input() ?>
                            <label for="asset_file_<?= esc((string) ($session['id'] ?? 0)) ?>">File bytes (max <?= esc((string) $maxUploadMb) ?> MB)</label>
                            <input type="file" id="asset_file_<?= esc((string) ($session['id'] ?? 0)) ?>" name="asset_file" required>
                            <div class="fm-form__actions">
                                <button type="submit" class="fm-btn fm-btn--primary">Complete upload</button>
                                <button type="button" class="fm-btn" data-direct-upload="<?= esc((string) ($session['id'] ?? 0)) ?>">Send directly to storage</button>
                            </div>
                            <p class="fm-muted">"Send directly" uploads straight to object storage with a short-lived signed URL (falls back to the normal path when unavailable).</p>
                        </form>
                    <?php elseif ($status === 'uploaded'): ?>
                        <p class="fm-muted" role="status">Bytes received and quarantined — inspection pending.</p>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>

        <h2>Recent versions</h2>
        <?php if ($recentVersions === []): ?>
            <div class="fm-empty" role="status">
                <p>No versions yet — completed uploads appear here with their inspection state.</p>
            </div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Asset</th>
                    <th scope="col">Version</th>
                    <th scope="col">State</th>
                    <th scope="col">Size</th>
                    <th scope="col">Uploaded</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($recentVersions as $version): ?>
                    <tr>
                        <td>#<?= esc((string) ($version['asset_id'] ?? 0)) ?>
                            <span class="fm-badge"><?= esc((string) ($version['asset_class'] ?? '')) ?></span>
                        </td>
                        <td>v<?= esc((string) ($version['version_no'] ?? 0)) ?></td>
                        <td>
                            <?php $status = (string) ($version['status'] ?? ''); ?>
                            <?php if ($status === 'ready'): ?>
                                <span class="fm-badge fm-badge--ok"><?= esc((string) ($version['status_label'] ?? $status)) ?></span>
                            <?php elseif (in_array($status, ['failed', 'rejected'], true)): ?>
                                <span class="fm-badge fm-badge--danger"><?= esc((string) ($version['status_label'] ?? $status)) ?></span>
                            <?php else: ?>
                                <span class="fm-badge fm-badge--muted"><?= esc((string) ($version['status_label'] ?? $status)) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><?= esc((string) ($version['size_bytes'] ?? '—')) ?></td>
                        <td><?= esc((string) ($version['created_at'] ?? '—')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <h2>Start a new upload session</h2>
        <form method="post" action="/creator/assets/upload-intents" class="fm-form fm-form--narrow">
            <?= csrf_input() ?>

            <label for="asset_class">Storage class</label>
            <select id="asset_class" name="asset_class" required>
                <?php if ($assetClasses === []): ?>
                    <option value="private-master">private-master</option>
                <?php else: ?>
                    <?php foreach ($assetClasses as $class): ?>
                        <option value="<?= esc($class) ?>"><?= esc($class) ?></option>
                    <?php endforeach; ?>
                <?php endif; ?>
            </select>
            <p class="fm-muted">Private-master files are never publicly reachable; public assets are covers/previews.</p>

            <label for="kind">Purpose</label>
            <select id="kind" name="kind" required>
                <?php foreach ($kinds as $kind): ?>
                    <option value="<?= esc($kind) ?>"><?= esc($kind) ?></option>
                <?php endforeach; ?>
            </select>

            <label for="extension">File format</label>
            <select id="extension" name="extension" required>
                <?php foreach ($allowedFormats as $format): ?>
                    <option value="<?= esc($format) ?>"><?= esc($format) ?></option>
                <?php endforeach; ?>
            </select>

            <label for="original_filename">Original filename (optional, display only)</label>
            <input type="text" id="original_filename" name="original_filename" value="<?= esc(old('original_filename')) ?>" maxlength="255">
            <p class="fm-muted">Never used as the storage key — keys are server-generated.</p>

            <label for="declared_size">Declared size in bytes (optional)</label>
            <input type="number" id="declared_size" name="declared_size" min="1" value="<?= esc(old('declared_size')) ?>">

            <label for="declared_checksum">Declared SHA-256 checksum (optional, 64 hex chars)</label>
            <input type="text" id="declared_checksum" name="declared_checksum" maxlength="64" value="<?= esc(old('declared_checksum')) ?>">

            <label for="product_id">Product id (optional)</label>
            <input type="number" id="product_id" name="product_id" min="1" value="<?= esc(old('product_id')) ?>">

            <button type="submit" class="fm-btn fm-btn--primary">Start upload session</button>
        </form>
    <?php endif; ?>
</section>

<script>
// S3-M02 progressive enhancement: fetch the presigned capability, PUT the
// file straight to storage, then complete the session WITHOUT proxying the
// bytes through PHP. Falls back to the multipart submit whenever the
// endpoint answers the proxied mode or the PUT fails. The signed URL is
// used in-flight only — never stored, never logged client-side.
(function () {
    'use strict';

    document.querySelectorAll('[data-direct-upload]').forEach(function (button) {
        button.addEventListener('click', function () {
            var sessionId = button.getAttribute('data-direct-upload');
            var form = button.closest('form');
            var input = form ? form.querySelector('input[type=file]') : null;

            if (!input || !input.files.length) {
                alert('Choose a file first.');
                return;
            }

            var file = input.files[0];
            button.disabled = true;

            fetch('/creator/assets/sessions/' + sessionId + '/capability', {
                headers: { 'Accept': 'application/json' }
            }).then(function (response) {
                if (!response.ok) { throw new Error('Capability request failed (' + response.status + ').'); }
                return response.json();
            }).then(function (capability) {
                if (!capability.upload) {
                    alert('Direct upload unavailable for this session — use the normal Complete upload button.');
                    return;
                }

                return fetch(capability.upload.url, {
                    method: capability.upload.method,
                    headers: capability.upload.required_headers,
                    body: file
                }).then(function (put) {
                    if (!put.ok) { throw new Error('Direct upload failed (' + put.status + ').'); }

                    // The bytes are at the staging key now — complete WITHOUT
                    // the file part (the direct mode) by disabling the input
                    // so the multipart submit posts no file.
                    input.disabled = true;
                    input.required = false;
                    form.submit();
                });
            }).catch(function (error) {
                alert(error.message || 'Direct upload failed.');
            }).finally(function () {
                button.disabled = false;
            });
        });
    });
})();
</script>
<?= $this->endSection() ?>
