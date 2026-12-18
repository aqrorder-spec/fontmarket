<?php declare(strict_types=1);
/**
 * Admin: payout reconciliation items (FIN-006).
 *
 * ViewModel-only (PRD §27.3/27.6): rows + display strings from the
 * controller; esc() everywhere.
 *
 * @var string $title
 * @var bool   $permissionDenied
 * @var list<array<string, mixed>> $items
 * @var array<string, int|bool>    $pagination
 * @var string|null $notice
 * @var string|null $noticeError
 */
$title            = $title ?? 'Payout reconciliation';
$permissionDenied = $permissionDenied ?? false;
$items            = $items ?? [];
$pagination       = $pagination ?? [];
$notice           = $notice ?? null;
$noticeError      = $noticeError ?? null;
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
        <?php if ($items === []): ?>
            <div class="fm-empty" role="status">
                <p>No reconciliation items yet — they appear once
                   <code>spark finance:reconcile-payouts</code> runs against sent
                   transfers.</p>
            </div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Payout transfer</th>
                    <th scope="col">Expected</th>
                    <th scope="col">Observed</th>
                    <th scope="col">Source</th>
                    <th scope="col">Status</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td>#<?= esc((string) ($item['payout_transaction_id'] ?? 0)) ?></td>
                        <td><?= esc((string) ($item['expected_display'] ?? '')) ?></td>
                        <td><?= ($item['observed_display'] ?? null) !== null ? esc((string) $item['observed_display']) : '—' ?></td>
                        <td><?= esc((string) ($item['source'] ?? '')) ?></td>
                        <td><span class="fm-badge <?= esc((string) ($item['status_class'] ?? '')) ?>"><?= esc((string) ($item['status'] ?? '')) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <nav class="fm-pagination" aria-label="Reconciliation pagination">
                <span class="fm-muted">Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?> (<?= esc((string) ($pagination['total'] ?? 0)) ?> items)</span>
            </nav>
        <?php endif; ?>

        <p class="fm-muted">The provider report source is a fake echo today (DEC-006/011);
           mismatch handling lights up unchanged when the real adapter lands.</p>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
