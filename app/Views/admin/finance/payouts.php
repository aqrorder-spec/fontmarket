<?php declare(strict_types=1);
/**
 * Admin: payout request workflow (FIN-004/005).
 *
 * ViewModel-only (PRD §27.3/27.6): rows + capability-derived display strings
 * arrived from the controller; esc() everywhere; forms carry csrf_input().
 *
 * @var string $title
 * @var bool   $permissionDenied
 * @var list<array<string, mixed>> $payouts
 * @var array<string, int|bool>    $pagination
 * @var string                    $status
 * @var list<string>               $statusFilters
 * @var string|null $notice
 * @var string|null $noticeError
 */
$title         = $title ?? 'Payout requests';
$permissionDenied = $permissionDenied ?? false;
$payouts       = $payouts ?? [];
$pagination    = $pagination ?? [];
$status        = $status ?? 'all';
$statusFilters = $statusFilters ?? [];
$notice        = $notice ?? null;
$noticeError   = $noticeError ?? null;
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

    <?php if ($permissionDenied): ?>
        <div class="fm-empty" role="alert">
            <h2 class="fm-admin__denied">Permission denied</h2>
            <p class="fm-muted">You do not have permission to read the platform ledger
               (finance.ledger.read).</p>
        </div>
    <?php else: ?>
        <div class="fm-admin__toolbar">
            <?php foreach ($statusFilters as $filter): ?>
                <?php $selected = $status === $filter; ?>
                <a class="fm-btn <?= $selected ? 'fm-btn--primary' : 'fm-btn--ghost' ?>"
                   href="/admin/finance/payouts?status=<?= esc($filter) ?>">
                    <?= esc(ucfirst($filter)) ?>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if ($payouts === []): ?>
            <div class="fm-empty" role="status">
                <p>No payout requests in this view yet.</p>
            </div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Reference</th>
                    <th scope="col">Creator</th>
                    <th scope="col">Amount</th>
                    <th scope="col">Status</th>
                    <th scope="col">Reason</th>
                    <th scope="col">Requested</th>
                    <th scope="col">Actions</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($payouts as $payout): ?>
                    <tr>
                        <td><code><?= esc((string) ($payout['payout_ref'] ?? '')) ?></code></td>
                        <td>#<?= esc((string) ($payout['creator_id'] ?? 0)) ?></td>
                        <td><?= esc((string) ($payout['amount_display'] ?? '')) ?></td>
                        <td><span class="fm-badge <?= esc((string) ($payout['status_class'] ?? '')) ?>"><?= esc((string) ($payout['status'] ?? '')) ?></span></td>
                        <td><?= esc((string) ($payout['reason'] ?? '')) !== '' ? esc((string) $payout['reason']) : '—' ?></td>
                        <td><?= esc((string) ($payout['created_at'] ?? '')) ?></td>
                        <td>
                            <?php if (($payout['status'] ?? '') === 'requested'): ?>
                                <form class="fm-inline" method="post"
                                      action="/admin/finance/payouts/<?= esc((string) ($payout['id'] ?? 0)) ?>/approve">
                                    <?= csrf_input() ?>
                                    <button type="submit" class="fm-btn fm-btn--primary">Approve</button>
                                </form>
                            <?php elseif (($payout['status'] ?? '') === 'approved'): ?>
                                <form class="fm-inline" method="post"
                                      action="/admin/finance/payouts/<?= esc((string) ($payout['id'] ?? 0)) ?>/process">
                                    <?= csrf_input() ?>
                                    <label class="fm-muted" for="provider_ref_<?= esc((string) ($payout['id'] ?? 0)) ?>">Provider ref (optional)</label>
                                    <input type="text" id="provider_ref_<?= esc((string) ($payout['id'] ?? 0)) ?>"
                                           name="provider_ref" maxlength="191">
                                    <button type="submit" class="fm-btn fm-btn--primary">Process</button>
                                </form>
                            <?php else: ?>
                                <span class="fm-muted" aria-hidden="true">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <nav class="fm-pagination" aria-label="Payouts pagination">
                <?php if ((bool) ($pagination['hasPrevious'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost" href="/admin/finance/payouts?status=<?= esc($status) ?>&amp;page=<?= esc((string) max(1, (int) ($pagination['page'] ?? 1) - 1)) ?>">Previous</a>
                <?php endif; ?>
                <span class="fm-muted">Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?> (<?= esc((string) ($pagination['total'] ?? 0)) ?> requests)</span>
                <?php if ((bool) ($pagination['hasNext'] ?? false)): ?>
                    <a class="fm-btn fm-btn--ghost" href="/admin/finance/payouts?status=<?= esc($status) ?>&amp;page=<?= esc((string) ((int) ($pagination['page'] ?? 1) + 1)) ?>">Next</a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>

        <p class="fm-muted">Processing records the outbound transfer; the provider
           execution itself is TBD (DEC-006/011) and closed by reconciliation.</p>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
