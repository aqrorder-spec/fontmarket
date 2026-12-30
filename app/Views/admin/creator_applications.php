<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<section class="fm-admin-queue">
    <h1>Creator applications</h1>

    <?php if ($permissionDenied): ?>
        <div class="fm-alert fm-alert--error" role="alert">
            <p><strong>Permission denied.</strong></p>
            <p class="fm-muted">You need the creator application review permission to open this queue.</p>
        </div>
    <?php elseif ($applications === []): ?>
        <div class="fm-empty" role="status">
            <p><strong>The decision queue is empty.</strong></p>
            <p class="fm-muted">No creator applications are waiting for a review right now.</p>
        </div>
    <?php else: ?>
        <?php if (! empty($errors)): ?>
            <div class="fm-alert fm-alert--error" role="alert">
                <ul>
                    <?php foreach ($errors as $field => $message): ?>
                        <li><?= esc($field) ?>: <?= esc($message) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <?php if ($success !== null): ?>
            <div class="fm-alert fm-alert--success" role="status">
                <?= esc($success) ?>
            </div>
        <?php endif; ?>

        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">ID</th>
                <th scope="col">Applicant user</th>
                <th scope="col">Creator name</th>
                <th scope="col">Portfolio</th>
                <th scope="col">Motivation</th>
                <th scope="col">Status</th>
                <th scope="col">Submitted at</th>
                <th scope="col">Decision</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($applications as $application): ?>
                <tr>
                    <td><?= esc($application['id']) ?></td>
                    <td><?= esc($application['user_id']) ?></td>
                    <td><?= esc($application['display_name']) ?></td>
                    <td>
                        <?php if (! empty($application['portfolio_url'])): ?>
                            <a href="<?= esc($application['portfolio_url'], 'attr') ?>" rel="noopener noreferrer nofollow" target="_blank">Open</a>
                        <?php else: ?>
                            <span class="fm-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="fm-badge"><?= esc($application['status_label']) ?></span></td>
                    <td><?= esc($application['submitted_at']) ?></td>
                    <?php if (! empty($application['motivation'])): ?>
                        <!-- PM-RIDER-01 (§3.4): the collected motivation finally reaches
                             the reviewer (bounded at collection, max_length[2000]). -->
                        <td class="fm-motivation-cell" title="<?= esc($application['motivation'], 'attr') ?>">
                            <?= esc(mb_strimwidth($application['motivation'], 0, 160, '…')) ?>
                        </td>
                    <?php else: ?>
                        <td><span class="fm-muted">—</span></td>
                    <?php endif; ?>
                    <td>
                        <form method="post"
                              action="/admin/creators/applications/<?= esc((string) $application['id'], 'attr') ?>/decision"
                              class="fm-inline-form">
                            <?= csrf_input() ?>
                            <label class="fm-sr-only" for="decision-<?= esc((string) $application['id'], 'attr') ?>">Decision</label>
                            <select name="status" id="decision-<?= esc((string) $application['id'], 'attr') ?>">
                                <?php foreach ($decisionTargets as $value => $label): ?>
                                    <option value="<?= esc($value, 'attr') ?>"><?= esc($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <label class="fm-sr-only" for="note-<?= esc((string) $application['id'], 'attr') ?>">Note</label>
                            <input type="text" name="note" id="note-<?= esc((string) $application['id'], 'attr') ?>"
                                   maxlength="2000" placeholder="Decision note">
                            <button type="submit" class="fm-btn fm-btn--primary fm-btn--sm">Apply</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($pagination !== null && $pagination['totalPages'] > 1): ?>
            <nav class="fm-pagination" aria-label="Queue pagination">
                <?php if ($pagination['hasPrevious']): ?>
                    <a class="fm-btn fm-btn--ghost"
                       href="?page=<?= esc((string) max(1, $pagination['page'] - 1), 'attr') ?>">Previous</a>
                <?php endif; ?>
                <span class="fm-muted">
                    Page <?= esc((string) $pagination['page']) ?> of <?= esc((string) $pagination['totalPages']) ?>
                    (<?= esc((string) $pagination['total']) ?> pending)
                </span>
                <?php if ($pagination['hasNext']): ?>
                    <a class="fm-btn fm-btn--ghost"
                       href="?page=<?= esc((string) ($pagination['page'] + 1), 'attr') ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
