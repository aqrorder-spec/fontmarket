<?php declare(strict_types=1);
/**
 * Admin: the marketplace operating mode surface (D28-MOM-SURFACE-01 —
 * the MOM state machine's HTTP half over MOM-00..08).
 *
 * ViewModel-only (PRD §27.3/27.6): the active configuration card, the
 * open-transition card (with its preflight report + the maker-checker
 * actions), the bounded recent history, and the request form. esc() on
 * every dynamic output; CSRF token in every form. The preflight report
 * and impact summary are JSON strings rendered inside <pre> (scalar
 * passthrough of the machine's own recorded snapshot).
 *
 * @var string                     $title
 * @var bool                       $canManage
 * @var bool                       $permissionDenied
 * @var string|null                $notice
 * @var string|null                $noticeError
 * @var array<string, mixed>|null  $configuration
 * @var array<string, mixed>|null  $openTransition
 * @var list<array<string, mixed>> $recent
 * @var list<string>               $modeTargets
 */
$title            = $title ?? 'Marketplace operating mode';
$canManage        = $canManage ?? false;
$permissionDenied = $permissionDenied ?? false;
$notice           = $notice ?? null;
$noticeError      = $noticeError ?? null;
$configuration    = $configuration ?? null;
$openTransition   = $openTransition ?? null;
$recent           = $recent ?? [];
$modeTargets      = $modeTargets ?? [];
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1><?= esc($title) ?></h1>

    <?php if ($notice !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc($notice) ?></div>
    <?php endif; ?>
    <?php if ($noticeError !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc($noticeError) ?></div>
    <?php endif; ?>

    <?php if (! $canManage || $permissionDenied): ?>
        <div class="fm-empty" role="alert">
            <h2 class="fm-admin__denied">Permission denied</h2>
            <p class="fm-muted">ADMIN_SETTINGS_MANAGE is required to view the operating-mode surface.</p>
        </div>
    <?php else: ?>

        <?php if ($configuration === null): ?>
            <div class="fm-empty" role="alert">
                <h2>No active marketplace configuration</h2>
                <p class="fm-muted">The seeded configuration is missing — the mode machinery is
                   fail-closed until a configuration is published.</p>
            </div>
        <?php else: ?>
            <section class="fm-admin__section">
                <h2>Current configuration</h2>
                <p>
                    Operating mode:
                    <span class="fm-badge fm-badge--ok"><?= esc($configuration['operating_mode']) ?></span>
                    &middot; version <strong><?= (int) $configuration['version'] ?></strong>
                    &middot; status <strong><?= esc($configuration['status']) ?></strong>
                    &middot; <?= (int) $configuration['overrides'] ?> capability override(s)
                </p>
                <p class="fm-muted">Scope: <?= esc($configuration['marketplace_key']) ?> /
                   <?= esc($configuration['scope_type']) ?> / <?= esc($configuration['scope_key']) ?>.
                   The mode verdict itself is an owner gate — this surface only operates the machine.</p>
            </section>

            <section class="fm-admin__section">
                <h2>Open transition</h2>
                <?php if ($openTransition === null): ?>
                    <p class="fm-muted">None — the machine is at rest.</p>
                <?php else: ?>
                    <p>
                        #<?= (int) $openTransition['id'] ?>:
                        <strong><?= esc($openTransition['from_mode']) ?></strong> &rarr;
                        <strong><?= esc($openTransition['to_mode']) ?></strong>
                        &middot; status <strong><?= esc($openTransition['status']) ?></strong>
                    </p>
                    <?php if ($openTransition['impact_summary'] !== null): ?>
                        <p class="fm-muted">Impact: <?= esc($openTransition['impact_summary']) ?></p>
                    <?php endif; ?>

                    <?php if ($openTransition['status'] === 'BLOCKED'): ?>
                        <p class="fm-flash fm-flash--error" role="alert">
                            Blocked by preflight — the report is below (a persisted terminal state;
                            request a NEW transition after clearing the blockers).</p>
                        <?php if ($openTransition['preflight_result'] !== null): ?>
                            <pre class="fm-mono"><?= esc($openTransition['preflight_result']) ?></pre>
                        <?php endif; ?>
                    <?php else: ?>
                        <?php if ($openTransition['preflight_result'] !== null): ?>
                            <details>
                                <summary class="fm-muted">Preflight report</summary>
                                <pre class="fm-mono"><?= esc($openTransition['preflight_result']) ?></pre>
                            </details>
                        <?php endif; ?>

                        <?php if ($openTransition['status'] === 'AWAITING_APPROVAL'): ?>
                            <form method="post" action="<?= esc(route_to('settings-mode-approve', (int) $openTransition['id'])) ?>" class="fm-inline-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="fm-btn fm-btn--small">Approve (checker)</button>
                            </form>
                            <form method="post" action="<?= esc(route_to('settings-mode-cancel', (int) $openTransition['id'])) ?>" class="fm-inline-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="fm-btn fm-btn--small">Cancel</button>
                            </form>
                        <?php elseif ($openTransition['status'] === 'APPROVED'): ?>
                            <form method="post" action="<?= esc(route_to('settings-mode-execute', (int) $openTransition['id'])) ?>" class="fm-inline-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="fm-btn fm-btn--small">Execute now</button>
                            </form>
                            <form method="post" action="<?= esc(route_to('settings-mode-cancel', (int) $openTransition['id'])) ?>" class="fm-inline-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="fm-btn fm-btn--small">Cancel</button>
                            </form>
                        <?php else: ?>
                            <p class="fm-muted">The machine is mid-flight (<?= esc($openTransition['status']) ?>) —
                               refresh to see its progress.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </section>

            <section class="fm-admin__section">
                <h2>Request a transition</h2>
                <p class="fm-muted">Maker-checker: your request lands AWAITING_APPROVAL (or BLOCKED with the
                   preflight report when prerequisites are missing) and a DIFFERENT authorized actor approves.</p>
                <form method="post" action="<?= esc(route_to('settings-mode-request')) ?>">
                    <?= csrf_field() ?>
                    <p><label for="mom-target">Target mode</label><br>
                        <select id="mom-target" name="target_mode" required>
                            <?php foreach ($modeTargets as $target): ?>
                                <option value="<?= esc($target) ?>"><?= esc($target) ?></option>
                            <?php endforeach; ?>
                        </select></p>
                    <p><label for="mom-reason">Reason (audited)</label><br>
                        <input type="text" id="mom-reason" name="reason" maxlength="500" required></p>
                    <p><button type="submit" class="fm-btn fm-btn--primary">Request transition</button></p>
                </form>
            </section>

            <section class="fm-admin__section">
                <h2>Recent transitions</h2>
                <?php if ($recent === []): ?>
                    <div class="fm-empty" role="status"><p>No transitions recorded yet.</p></div>
                <?php else: ?>
                    <table class="fm-table">
                        <thead>
                        <tr>
                            <th scope="col">#</th>
                            <th scope="col">From &rarr; To</th>
                            <th scope="col">Status</th>
                            <th scope="col">Requested by</th>
                            <th scope="col">Requested at</th>
                            <th scope="col">Completed at</th>
                            <th scope="col">Failure</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($recent as $row): ?>
                            <tr>
                                <td><?= (int) $row['id'] ?></td>
                                <td><strong><?= esc($row['from_mode']) ?></strong> &rarr; <strong><?= esc($row['to_mode']) ?></strong></td>
                                <td>
                                    <?php
                                    $status = (string) $row['status'];
                                    $badge  = in_array($status, ['COMPLETED'], true) ? 'fm-badge--ok'
                                        : (in_array($status, ['BLOCKED', 'FAILED'], true) ? 'fm-badge--bad' : 'fm-badge--warn');
                                    ?>
                                    <span class="fm-badge <?= $badge ?>"><?= esc($status) ?></span>
                                </td>
                                <td><?= $row['requested_by'] !== null ? (int) $row['requested_by'] : '—' ?></td>
                                <td><?= esc($row['requested_at'] ?? '—') ?></td>
                                <td><?= esc($row['completed_at'] ?? '—') ?></td>
                                <td><?= $row['failure_code'] !== null ? esc($row['failure_code']) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
