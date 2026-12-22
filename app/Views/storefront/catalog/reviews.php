<?php declare(strict_types=1);
/**
 * Storefront: product reviews + rating summary (PRD v2.2 §6.11 ENG;
 * ADR-0026).
 *
 * ViewModel-only (PRD §27.3/27.6): $product, $reviews, $summary, $own,
 * $flags. ZERO queries here. Only APPROVED non-deleted reviews ever
 * arrive in $reviews (the query lane's floor); $own is the viewer's
 * own review (edit/delete surface); $flags carry cosmetic capability
 * flags only (RBAC-REQ-02 — the command re-checks on submit).
 * esc() on every dynamic output; csrf_input() in every form.
 *
 * @var string                 $title
 * @var array<string, mixed>|null  $product
 * @var array<string, mixed>|null  $reviews
 * @var array<string, mixed>|null  $summary
 * @var array<string, mixed>|null  $own
 * @var array<string, mixed>       $flags
 * @var string|null            $error
 */
$title   = $title ?? 'Reviews';
$product = $product ?? [];
$reviews = $reviews ?? null;
$summary = $summary ?? null;
$own     = $own ?? null;
$flags   = $flags ?? ['authenticated' => false, 'can_submit' => false, 'rating_min' => 1, 'rating_max' => 5];
$error   = $error ?? null;
$slug    = (string) ($product['slug'] ?? '');
$name    = (string) ($product['display_name'] ?? $slug);
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<article class="fm-reviews">
    <header class="fm-reviews__header">
        <h1>Reviews — <?= esc($name) ?></h1>
        <p class="fm-card-meta">
            <a href="<?= esc(route_to('catalog-products-show', $slug)) ?>">Back to the font page</a>
        </p>
        <?php if (session('message') !== null): ?>
            <div class="fm-alert fm-alert--success" role="status"><?= esc(session('message')) ?></div>
        <?php endif; ?>
        <?php if (session('error') !== null): ?>
            <div class="fm-alert fm-alert--error" role="alert"><?= esc(session('error')) ?></div>
        <?php endif; ?>
        <?php if ($error !== null): ?>
            <div class="fm-alert fm-alert--error" role="alert"><?= esc($error) ?></div>
        <?php endif; ?>
    </header>

    <?php if ($summary !== null): ?>
        <section class="fm-reviews__summary" aria-labelledby="rating-summary-heading">
            <h2 id="rating-summary-heading">Rating summary</h2>
            <p class="fm-money">
                <?= esc(number_format((float) ($summary['average_rating'] ?? 0), 2)) ?> average
                · <?= esc((string) ($summary['total_reviews'] ?? 0)) ?> review<?= ((int) ($summary['total_reviews'] ?? 0)) === 1 ? '' : 's' ?>
            </p>
            <table class="fm-table">
                <caption class="fm-sr-only">Rating distribution</caption>
                <tbody>
                <?php foreach ([5, 4, 3, 2, 1] as $stars): ?>
                    <tr>
                        <th scope="row"><?= esc((string) $stars) ?> star<?= $stars === 1 ? '' : 's' ?></th>
                        <td><?= esc((string) ($summary['rating_' . $stars . '_count'] ?? 0)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php endif; ?>

    <?php if ($own !== null): ?>
        <section class="fm-reviews__own" aria-labelledby="own-review-heading">
            <h2 id="own-review-heading">Your review</h2>
            <p class="fm-badge"><?= esc(ucfirst((string) ($own['status'] ?? 'pending'))) ?></p>
            <?php if ((bool) ($own['visible'] ?? false)): ?>
                <p class="fm-muted">Your review is publicly visible.</p>
            <?php else: ?>
                <p class="fm-muted">Your review is awaiting moderation and is not publicly visible yet.</p>
            <?php endif; ?>

            <?php if ((bool) ($own['editable'] ?? false)): ?>
                <form method="post" action="<?= esc(route_to('engagement-review-update', (int) ($own['id'] ?? 0))) ?>">
                    <?= csrf_input() ?>
                    <label for="own-rating">Rating (<?= esc((string) $flags['rating_min']) ?>-<?= esc((string) $flags['rating_max']) ?>)</label>
                    <input type="number" id="own-rating" name="rating" min="<?= esc((string) $flags['rating_min']) ?>"
                           max="<?= esc((string) $flags['rating_max']) ?>" value="<?= esc((string) ($own['rating'] ?? 5)) ?>" required>
                    <label for="own-title">Title (optional)</label>
                    <input type="text" id="own-title" name="title" maxlength="120"
                           value="<?= esc((string) ($own['title'] ?? '')) ?>">
                    <label for="own-body">Review</label>
                    <textarea id="own-body" name="body" rows="4" required><?= esc((string) ($own['body'] ?? '')) ?></textarea>
                    <button type="submit" class="fm-btn fm-btn--primary">Update your review</button>
                </form>
            <?php else: ?>
                <blockquote class="fm-reviews__body">
                    <strong><?= esc((string) ($own['rating'] ?? '')) ?>/5</strong>
                    <?php if (! empty($own['title'])): ?> — <?= esc((string) $own['title']) ?><?php endif; ?>
                    <p><?= esc((string) ($own['body'] ?? '')) ?></p>
                </blockquote>
            <?php endif; ?>

            <form method="post" action="<?= esc(route_to('engagement-review-delete', (int) ($own['id'] ?? 0))) ?>">
                <?= csrf_input() ?>
                <button type="submit" class="fm-btn">Delete your review</button>
            </form>
        </section>
    <?php elseif (! empty($flags['can_submit'])): ?>
        <section class="fm-reviews__submit" aria-labelledby="submit-review-heading">
            <h2 id="submit-review-heading">Write a review</h2>
            <p class="fm-muted">You purchased this font — your review will appear after moderation.</p>
            <form method="post" action="<?= esc(route_to('engagement-product-review-submit', $slug)) ?>">
                <?= csrf_input() ?>
                <label for="review-rating">Rating (<?= esc((string) $flags['rating_min']) ?>-<?= esc((string) $flags['rating_max']) ?>)</label>
                <input type="number" id="review-rating" name="rating" min="<?= esc((string) $flags['rating_min']) ?>"
                       max="<?= esc((string) $flags['rating_max']) ?>" required>
                <label for="review-title">Title (optional)</label>
                <input type="text" id="review-title" name="title" maxlength="120">
                <label for="review-body">Review</label>
                <textarea id="review-body" name="body" rows="4" required></textarea>
                <button type="submit" class="fm-btn fm-btn--primary">Submit review</button>
            </form>
        </section>
    <?php elseif (empty($flags['authenticated'])): ?>
        <p class="fm-muted"><a href="<?= esc(route_to('auth-login')) ?>">Sign in</a> to review this font after a completed purchase.</p>
    <?php else: ?>
        <p class="fm-muted">Only buyers who completed a purchase of this font can review it.</p>
    <?php endif; ?>

    <section class="fm-reviews__list" aria-labelledby="reviews-heading">
        <h2 id="reviews-heading">Buyer reviews</h2>
        <?php if ($reviews === null): ?>
            <p class="fm-muted">Loading reviews failed. Please try again.</p>
        <?php elseif (($reviews['rows'] ?? []) === []): ?>
            <p class="fm-muted">No reviews yet.</p>
        <?php else: ?>
            <ul class="fm-reviews__items">
                <?php foreach ($reviews['rows'] as $review): ?>
                    <li class="fm-review">
                        <header class="fm-review__header">
                            <strong><?= esc((string) ($review['reviewer_label'] ?? 'Anonymous buyer')) ?></strong>
                            <span class="fm-badge"><?= esc((string) ($review['rating'] ?? '')) ?>/5</span>
                            <time datetime="<?= esc((string) ($review['created_at'] ?? '')) ?>">
                                <?= esc((string) ($review['created_at'] ?? '')) ?>
                            </time>
                        </header>
                        <?php if (! empty($review['title'])): ?>
                            <h3><?= esc((string) $review['title']) ?></h3>
                        <?php endif; ?>
                        <p><?= esc((string) ($review['body'] ?? '')) ?></p>
                        <?php if (! empty($flags['authenticated'])): ?>
                            <details class="fm-review__report">
                                <summary>Report this review</summary>
                                <form method="post" action="<?= esc(route_to('engagement-review-report', (int) ($review['id'] ?? 0))) ?>">
                                    <?= csrf_input() ?>
                                    <label for="report-reason-<?= esc((string) ($review['id'] ?? '')) ?>">Reason</label>
                                    <input type="text" id="report-reason-<?= esc((string) ($review['id'] ?? '')) ?>"
                                           name="reason" maxlength="200" required>
                                    <label for="report-details-<?= esc((string) ($review['id'] ?? '')) ?>">Details (optional)</label>
                                    <textarea id="report-details-<?= esc((string) ($review['id'] ?? '')) ?>" name="details"
                                              rows="2" maxlength="2000"></textarea>
                                    <button type="submit" class="fm-btn">Send report</button>
                                </form>
                            </details>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ((int) ($reviews['totalPages'] ?? 1) > 1): ?>
                <nav class="fm-pagination" aria-label="Review pages">
                    <?php for ($p = 1, $pages = (int) ($reviews['totalPages'] ?? 1); $p <= $pages; $p++): ?>
                        <?php if ($p === (int) ($reviews['page'] ?? 1)): ?>
                            <span aria-current="page"><?= esc((string) $p) ?></span>
                        <?php else: ?>
                            <a href="<?= esc(site_url('catalog/products/' . $slug . '/reviews')) ?>?page=<?= esc((string) $p) ?>">
                                <?= esc((string) $p) ?>
                            </a>
                        <?php endif; ?>
                    <?php endfor; ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </section>
</article>
<?= $this->endSection() ?>
