<?php declare(strict_types=1);
/**
 * Admin: review detail + moderation decision + report resolution
 * (PRD v2.2 §6.11 ENG; engagement.reviews.moderate surface).
 *
 * ViewModel-only (PRD §27.3/27.6). States: full review evidence row
 * (moderation history), decision form (approve/reject/suspend/
 * re-instate with reason), per-report resolution forms (dismiss/
 * confirm — the review status decision stays a separate explicit
 * action). esc() on every dynamic output; csrf_input() in every form.
 *
 * @var string                     $title
 * @var array<string, mixed>       $review
 * @var list<array<string, mixed>>|null $reports
 * @var list<string>               $statuses
 */
$title    = $title ?? 'Review';
$review   = $review ?? [];
$reports  = $reports ?? null;
$statuses = $statuses ?? [];
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Review #<?= esc((string) ($review['id'] ?? '')) ?></h1>
    <p class="fm-muted"><a href="<?= esc(route_to('admin-engagement-reviews')) ?>">Back to the moderation queue</a></p>

    <?php if (session('message') !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>
    <?php if (session('error') !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>

    <section class="fm-admin__section">
        <h2>Evidence</h2>
        <table class="fm-table">
            <tbody>
            <tr><th scope="row">Product</th><td>#<?= esc((string) ($review['product_id'] ?? '')) ?></td></tr>
            <tr><th scope="row">Buyer</th><td>#<?= esc((string) ($review['buyer_id'] ?? '')) ?></td></tr>
            <tr><th scope="row">Rating</th><td><?= esc((string) ($review['rating'] ?? '')) ?>/5</td></tr>
            <tr><th scope="row">Title</th><td><?= esc((string) ($review['title'] ?? '—')) ?></td></tr>
            <tr><th scope="row">Body</th><td><?= esc((string) ($review['body'] ?? '')) ?></td></tr>
            <tr><th scope="row">Status</th><td><span class="fm-badge"><?= esc((string) ($review['status'] ?? '')) ?></span></td></tr>
            <tr><th scope="row">Moderation reason</th><td><?= esc((string) ($review['moderation_reason'] ?? '—')) ?></td></tr>
            <tr><th scope="row">Moderated by</th><td><?= $review['moderated_by'] === null ? '—' : ('#' . esc((string) $review['moderated_by'])) ?></td></tr>
            <tr><th scope="row">Moderated at</th><td><?= esc((string) ($review['moderated_at'] ?? '—')) ?></td></tr>
            <tr><th scope="row">Submitted</th><td><?= esc((string) ($review['created_at'] ?? '')) ?></td></tr>
            <tr><th scope="row">Owner-deleted</th><td><?= esc((string) ($review['deleted_at'] ?? 'no')) ?></td></tr>
            </tbody>
        </table>
    </section>

    <?php if (($review['deleted_at'] ?? null) === null): ?>
        <section class="fm-admin__section">
            <h2>Moderation decision</h2>
            <form method="post" action="<?= esc(route_to('admin-engagement-review-moderate', (int) ($review['id'] ?? 0))) ?>">
                <?= csrf_input() ?>
                <label for="moderate-status">Target status</label>
                <select id="moderate-status" name="status" required>
                    <?php foreach ($statuses as $statusValue): ?>
                        <option value="<?= esc($statusValue) ?>"><?= esc($statusValue) ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="moderate-reason">Reason (required for reject / suspend)</label>
                <input type="text" id="moderate-reason" name="reason" maxlength="500">
                <button type="submit" class="fm-btn fm-btn--primary">Record decision</button>
            </form>
            <p class="fm-muted">Legal transitions: pending → approved |
               rejected · approved → suspended · suspended → approved.
               The review row is never deleted.</p>
        </section>
    <?php else: ?>
        <p class="fm-muted">The owner withdrew this review — it stays as
           evidence and no further moderation action applies.</p>
    <?php endif; ?>

    <section class="fm-admin__section">
        <h2>Reports</h2>
        <?php if ($reports === null): ?>
            <p class="fm-muted">Loading reports failed. Please try again.</p>
        <?php elseif ($reports === []): ?>
            <p class="fm-muted">No reports for this review.</p>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">Reporter</th>
                    <th scope="col">Reason</th>
                    <th scope="col">Status</th>
                    <th scope="col">Resolution</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($reports as $report): ?>
                    <tr>
                        <td>#<?= esc((string) ($report['id'] ?? '')) ?></td>
                        <td>#<?= esc((string) ($report['reporter_id'] ?? '')) ?></td>
                        <td><?= esc((string) ($report['reason'] ?? '')) ?></td>
                        <td><span class="fm-badge"><?= esc((string) ($report['status'] ?? '')) ?></span></td>
                        <td>
                            <?php if (($report['status'] ?? '') === 'open'): ?>
                                <form method="post"
                                      action="<?= esc(route_to('admin-engagement-review-resolve-report', (int) ($review['id'] ?? 0))) ?>">
                                    <?= csrf_input() ?>
                                    <input type="hidden" name="report_id" value="<?= esc((string) ($report['id'] ?? '')) ?>">
                                    <select name="resolution" required>
                                        <option value="dismissed">Dismiss</option>
                                        <option value="confirmed">Confirm violation</option>
                                    </select>
                                    <input type="text" name="reason" maxlength="500" placeholder="Resolution reason" required>
                                    <button type="submit" class="fm-btn">Resolve</button>
                                </form>
                            <?php else: ?>
                                <?= esc((string) ($report['moderation_reason'] ?? '—')) ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="fm-muted">Confirming a violation records the finding;
               suspending or rejecting the review itself is a separate
               explicit decision above (a report never auto-suspends).</p>
        <?php endif; ?>
    </section>
</div>
<?= $this->endSection() ?>
