<?php declare(strict_types=1);
/**
 * Admin: finance overview (FIN-003).
 *
 * ViewModel-only (PRD §27.3/27.6): capability flags, row arrays and display
 * strings arrived from the controller; esc() on every dynamic output.
 *
 * @var string $title
 * @var bool   $permissionDenied
 * @var list<array<string, mixed>> $totals
 * @var list<array<string, mixed>> $transactions
 * @var array<string, int|bool>    $pagination
 * @var string|null $notice
 * @var string|null $noticeError
 */
$title            = $title ?? 'Finance overview';
$permissionDenied = $permissionDenied ?? false;
$totals           = $totals ?? [];
$transactions     = $transactions ?? [];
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
        <h2>Totals — last 30 days</h2>
        <?php if ($totals === []): ?>
            <div class="fm-empty" role="status">
                <p>No ledger activity in the period yet.</p>
            </div>
        <?php else: ?>
            <?php foreach ($totals as $row): ?>
                <table class="fm-table">
                    <caption class="fm-muted"><?= esc((string) ($row['currency'] ?? '')) ?></caption>
                    <thead>
                    <tr>
                        <th scope="col">Gross sales</th>
                        <th scope="col">Commission</th>
                        <th scope="col">Refunds</th>
                        <th scope="col">Adjustments</th>
                        <th scope="col">Payable</th>
                        <th scope="col">Paid out</th>
                    </tr>
                    </thead>
                    <tbody>
                    <tr>
                        <td><?= esc((string) ($row['gross_display'] ?? '')) ?></td>
                        <td><?= esc((string) ($row['fee_display'] ?? '')) ?></td>
                        <td><?= esc((string) ($row['refund_display'] ?? '')) ?></td>
                        <td><?= esc((string) ($row['adjustment_display'] ?? '')) ?></td>
                        <td><?= esc((string) ($row['payable_display'] ?? '')) ?></td>
                        <td><?= esc((string) ($row['payout_display'] ?? '')) ?></td>
                    </tr>
                    </tbody>
                </table>
            <?php endforeach; ?>
        <?php endif; ?>

        <h2>Recent ledger transactions</h2>
        <?php if ($transactions === []): ?>
            <div class="fm-empty" role="status">
                <p>No ledger transactions recorded yet (settlements appear after the
                   first paid order).</p>
            </div>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Reference</th>
                    <th scope="col">Kind</th>
                    <th scope="col">Order</th>
                    <th scope="col">Payout</th>
                    <th scope="col">Commission snapshot</th>
                    <th scope="col">Recorded</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($transactions as $transaction): ?>
                    <tr>
                        <td><code><?= esc((string) ($transaction['txn_ref'] ?? '')) ?></code></td>
                        <td><?= esc((string) ($transaction['kind'] ?? '')) ?></td>
                        <td><?= ($transaction['order_id'] ?? null) !== null ? esc((string) $transaction['order_id']) : '—' ?></td>
                        <td><?= ($transaction['payout_ref'] ?? null) !== null ? '<code>' . esc((string) $transaction['payout_ref']) . '</code>' : '—' ?></td>
                        <td><code><?= esc(json_encode($transaction['commission_config'] ?? [], JSON_UNESCAPED_SLASHES)) ?></code></td>
                        <td><?= esc((string) ($transaction['created_at'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <nav class="fm-pagination" aria-label="Ledger pagination">
                <span class="fm-muted">Page <?= esc((string) ($pagination['page'] ?? 1)) ?> of <?= esc((string) ($pagination['totalPages'] ?? 1)) ?> (<?= esc((string) ($pagination['total'] ?? 0)) ?> transactions)</span>
            </nav>
        <?php endif; ?>

        <div class="fm-admin__toolbar">
            <a class="fm-btn fm-btn--ghost" href="/admin/finance/payouts">Payout requests</a>
            <a class="fm-btn fm-btn--ghost" href="/admin/finance/reconciliation">Reconciliation</a>
        </div>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
