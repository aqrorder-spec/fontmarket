<?php declare(strict_types=1);
/**
 * Admin: review moderation queue (PRD v2.2 §6.11 ENG;
 * engagement.reviews.moderate surface, moderator + admin).
 *
 * ViewModel-only (PRD §27.3/27.6). States: load error, empty queue,
 * status filter, queue table, open-reports table. esc() on every
 * dynamic output; links into the per-review decision page.
 *
 * @var string                     $title
 * @var list<array<string, mixed>>|null $rows
 * @var list<array<string, mixed>>|null $reports
 * @var string|null                $status
 * @var list<string>               $statuses
 * @var string|null                $error
 * @var array{page: int, total: int, totalPages: int} $queuePager   (PM4-ENG-03)
 * @var array{page: int, total: int, totalPages: int} $reportsPager (PM4-ENG-03)
 */
$title    = $title ?? 'Review moderation';
$rows     = $rows ?? null;
$reports  = $reports ?? null;
$status   = $status ?? null;
$statuses = $statuses ?? [];
$error    = $error ?? null;
$queuePager   = $queuePager ?? ['page' => 1, 'total' => 0, 'totalPages' => 1];
$reportsPager = $reportsPager ?? ['page' => 1, 'total' => 0, 'totalPages' => 1];

// PM4-ENG-03: one link builder for both pagers — keeps the status filter.
$queueLink = static function (int $page, int $reportsPage) use ($status): string {
    return site_url('admin/reviews') . '?' . http_build_query(array_filter([
        'status'      => $status,
        'page'        => $page > 1 ? $page : null,
        'reportsPage' => $reportsPage > 1 ? $reportsPage : null,
    ], static fn ($value) => $value !== null));
};
?>

<?= $this->extend('layouts/admin') ?>

<?= $this->section('content') ?>
<div class="fm-admin__page">
    <h1>Review moderation</h1>
    <p class="fm-muted">Pre-moderation queue: submitted reviews start
       pending and only become public after approval. Reported reviews
       wait for an explicit decision — a report never auto-suspends.</p>

    <?php if (session('message') !== null): ?>
        <div class="fm-flash fm-flash--ok" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>
    <?php if (session('error') !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <div class="fm-flash fm-flash--error" role="alert"><?= esc($error) ?></div>
    <?php endif; ?>

    <nav class="fm-admin__filters" aria-label="Status filter">
        <a href="<?= esc(site_url('admin/reviews')) ?>" class="fm-badge<?= $status === null ? ' fm-badge--ok' : '' ?>">all</a>
        <?php foreach ($statuses as $statusValue): ?>
            <a href="<?= esc(site_url('admin/reviews')) ?>?status=<?= esc($statusValue) ?>"
               class="fm-badge<?= $status === $statusValue ? ' fm-badge--ok' : '' ?>"><?= esc($statusValue) ?></a>
        <?php endforeach; ?>
    </nav>

    <section class="fm-admin__section">
        <h2>Review queue</h2>
        <?php if ($rows === null): ?>
            <p class="fm-muted">Loading the moderation queue failed. Please try again.</p>
        <?php elseif ($rows === []): ?>
            <p class="fm-muted">No reviews in this lane.</p>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">#</th>
                    <th scope="col">Product</th>
                    <th scope="col">Buyer</th>
                    <th scope="col">Rating</th>
                    <th scope="col">Status</th>
                    <th scope="col">Submitted</th>
                    <th scope="col">Action</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td>#<?= esc((string) ($row['id'] ?? '')) ?></td>
                        <td>#<?= esc((string) ($row['product_id'] ?? '')) ?></td>
                        <td><?= esc((string) ($row['reviewer_label'] ?? '')) ?></td>
                        <td><?= esc((string) ($row['rating'] ?? '')) ?>/5</td>
                        <td><span class="fm-badge"><?= esc((string) ($row['status'] ?? '')) ?></span></td>
                        <td><?= esc((string) ($row['created_at'] ?? '')) ?></td>
                        <td>
                            <a href="<?= esc(route_to('admin-engagement-review-detail', (int) ($row['id'] ?? 0))) ?>">Decide</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($queuePager['totalPages'] > 1): ?>
                <nav class="fm-admin__pager" aria-label="Review queue pages">
                    <span>Page <?= esc((string) $queuePager['page']) ?> of <?= esc((string) $queuePager['totalPages']) ?>
                        (<?= esc((string) $queuePager['total']) ?> reviews)</span>
                    <?php if ($queuePager['page'] > 1): ?>
                        <a rel="prev" href="<?= esc($queueLink($queuePager['page'] - 1, $reportsPager['page'])) ?>">Previous</a>
                    <?php endif; ?>
                    <?php if ($queuePager['page'] < $queuePager['totalPages']): ?>
                        <a rel="next" href="<?= esc($queueLink($queuePager['page'] + 1, $reportsPager['page'])) ?>">Next</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="fm-admin__section">
        <h2>Open reports</h2>
        <?php if ($reports === null): ?>
            <p class="fm-muted">Loading the report queue failed. Please try again.</p>
        <?php elseif ($reports === []): ?>
            <p class="fm-muted">No open reports.</p>
        <?php else: ?>
            <table class="fm-table">
                <thead>
                <tr>
                    <th scope="col">Report</th>
                    <th scope="col">Review</th>
                    <th scope="col">Reason</th>
                    <th scope="col">Review status</th>
                    <th scope="col">Filed</th>
                    <th scope="col">Action</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($reports as $report): ?>
                    <tr>
                        <td>#<?= esc((string) ($report['id'] ?? '')) ?></td>
                        <td>#<?= esc((string) ($report['review_id'] ?? '')) ?></td>
                        <td><?= esc((string) ($report['reason'] ?? '')) ?></td>
                        <td><span class="fm-badge"><?= esc((string) ($report['review_status'] ?? '')) ?></span></td>
                        <td><?= esc((string) ($report['created_at'] ?? '')) ?></td>
                        <td>
                            <a href="<?= esc(route_to('admin-engagement-review-detail', (int) ($report['review_id'] ?? 0))) ?>">Resolve</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($reportsPager['totalPages'] > 1): ?>
                <nav class="fm-admin__pager" aria-label="Open report pages">
                    <span>Page <?= esc((string) $reportsPager['page']) ?> of <?= esc((string) $reportsPager['totalPages']) ?>
                        (<?= esc((string) $reportsPager['total']) ?> open reports)</span>
                    <?php if ($reportsPager['page'] > 1): ?>
                        <a rel="prev" href="<?= esc($queueLink($queuePager['page'], $reportsPager['page'] - 1)) ?>">Previous</a>
                    <?php endif; ?>
                    <?php if ($reportsPager['page'] < $reportsPager['totalPages']): ?>
                        <a rel="next" href="<?= esc($queueLink($queuePager['page'], $reportsPager['page'] + 1)) ?>">Next</a>
                    <?php endif; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</div>
<?= $this->endSection() ?>
