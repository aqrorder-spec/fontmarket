<?php declare(strict_types=1);
/**
 * Creator: sales & payouts surface (FIN-003/004).
 *
 * ViewModel-only (PRD §27.3/27.6): the controller passed row arrays and
 * display strings; no queries, no permission resolution, no SQL here.
 * esc() on every dynamic output.
 *
 * @var string $title
 * @var list<array<string, mixed>> $statements
 * @var list<array<string, mixed>> $payables
 * @var list<array<string, mixed>> $payouts
 * @var list<string>               $currencies
 * @var array<string, int|bool>    $pagination
 * @var string|null $salesError
 * @var string|null $notice
 * @var string|null $noticeError
 * @var int|null    $page
 * @var int         $payoutMin
 */
$title      = $title ?? 'Your sales';
$statements = $statements ?? [];
$payables   = $payables ?? [];
$payouts    = $payouts ?? [];
$currencies = $currencies ?? ['USD'];
$pagination = $pagination ?? [];
$salesError = $salesError ?? null;
$notice     = $notice ?? null;
$noticeError = $noticeError ?? null;
$payoutMin  = $payoutMin ?? 0;
?>
<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<section class="fm-section">
    <h1><?= esc($title) ?></h1>
    <p class="fm-muted">Your earnings, statements and payout requests.</p>

    <?php if ($notice !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc($notice) ?></div>
    <?php endif; ?>
    <?php if ($noticeError !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc($noticeError) ?></div>
    <?php endif; ?>
    <?php if ($salesError !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc($salesError) ?></div>
    <?php endif; ?>

    <h2>Available payable</h2>
    <?php if ($payables === []): ?>
        <div class="fm-empty" role="status">
            <p>No payable balance yet — it appears after your first settled sale.</p>
        </div>
    <?php else: ?>
        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">Currency</th>
                <th scope="col">Payable</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($payables as $payable): ?>
                <tr>
                    <td><?= esc((string) ($payable['currency'] ?? '')) ?></td>
                    <td><?= esc((string) ($payable['payable_display'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h2>Request a payout</h2>
    <?php if ($payables === []): ?>
        <p class="fm-muted">You can request a payout once a payable balance exists
           (commission and payout policies are pending — TBD).</p>
    <?php else: ?>
        <form method="post" action="/creator/sales/payouts" class="fm-form__body" autocomplete="off">
            <?= csrf_input() ?>

            <label for="amount">Amount</label>
            <input type="text" id="amount" name="amount" inputmode="decimal"
                   placeholder="0.00" maxlength="16" required>

            <label for="currency">Currency</label>
            <select id="currency" name="currency" required>
                <?php foreach ($currencies as $currency): ?>
                    <option value="<?= esc($currency) ?>"><?= esc($currency) ?></option>
                <?php endforeach; ?>
            </select>

            <label for="reason">Reason (optional)</label>
            <input type="text" id="reason" name="reason" maxlength="191">

            <button type="submit" class="fm-btn fm-btn--primary">Request payout</button>
        </form>
        <p class="fm-muted">Payouts are reviewed by the finance team before processing
           (provider execution is TBD).</p>
    <?php endif; ?>

    <h2>Statements</h2>
    <?php if ($statements === []): ?>
        <div class="fm-empty" role="status">
            <p>No statements yet (generated per period once sales settle).</p>
        </div>
    <?php else: ?>
        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">Period</th>
                <th scope="col">Gross</th>
                <th scope="col">Commission</th>
                <th scope="col">Refunds</th>
                <th scope="col">Payable</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($statements as $statement): ?>
                <tr>
                    <td><?= esc((string) ($statement['period_start'] ?? '')) ?> — <?= esc((string) ($statement['period_end'] ?? '')) ?></td>
                    <td><?= esc((string) ($statement['gross_display'] ?? '')) ?></td>
                    <td><?= esc((string) ($statement['fee_display'] ?? '')) ?></td>
                    <td><?= esc((string) ($statement['refund_display'] ?? '')) ?></td>
                    <td><?= esc((string) ($statement['payable_display'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h2>Payout history</h2>
    <?php if ($payouts === []): ?>
        <div class="fm-empty" role="status">
            <p>No payout requests yet.</p>
        </div>
    <?php else: ?>
        <table class="fm-table">
            <thead>
            <tr>
                <th scope="col">Reference</th>
                <th scope="col">Amount</th>
                <th scope="col">Status</th>
                <th scope="col">Requested</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($payouts as $payout): ?>
                <tr>
                    <td><code><?= esc((string) ($payout['payout_ref'] ?? '')) ?></code></td>
                    <td><?= esc((string) ($payout['amount_display'] ?? '')) ?></td>
                    <td><span class="fm-badge <?= esc((string) ($payout['status_class'] ?? '')) ?>"><?= esc((string) ($payout['status'] ?? '')) ?></span></td>
                    <td><?= esc((string) ($payout['created_at'] ?? '')) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>
<?= $this->endSection() ?>
