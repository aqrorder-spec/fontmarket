<?php declare(strict_types=1);
/**
 * Account: wishlist manager (PRD v2.2 §6.11 ENG; ADR-0026).
 *
 * ViewModel-only (PRD §27.3/27.6): $wishlists. ZERO queries here.
 * Owner-only surface (session + command-side ownership floor — hidden
 * buttons are cosmetic, RBAC-REQ-04). esc() on every dynamic output;
 * csrf_input() in every form. The storefront product detail page
 * carries the add-to-wishlist form (STOREFRONT FM-ST-07 — a select of
 * the buyer's owned lists posting into AddItemToWishlist); this
 * manager remains the full list-management surface (create,
 * visibility switch, remove) and renders the add-outcome flash.
 *
 * @var string                     $title
 * @var array<string, mixed>|null  $wishlists
 * @var string|null                $error
 */
$title      = $title ?? 'My wishlists';
$wishlists  = $wishlists ?? null;
$error      = $error ?? null;
?>

<?= $this->extend('layouts/public') ?>

<?= $this->section('content') ?>
<div class="fm-wishlists">
    <h1><?= esc($title) ?></h1>

    <?php if (session('message') !== null): ?>
        <div class="fm-alert fm-alert--success" role="status"><?= esc(session('message')) ?></div>
    <?php endif; ?>
    <?php if (session('error') !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc(session('error')) ?></div>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <div class="fm-alert fm-alert--error" role="alert"><?= esc($error) ?></div>
    <?php endif; ?>

    <section class="fm-wishlists__create" aria-labelledby="create-wishlist-heading">
        <h2 id="create-wishlist-heading">Create a wishlist</h2>
        <form method="post" action="<?= esc(route_to('engagement-account-wishlists-create')) ?>">
            <?= csrf_input() ?>
            <label for="wishlist-name">Name</label>
            <input type="text" id="wishlist-name" name="name" maxlength="120" required>
            <button type="submit" class="fm-btn fm-btn--primary">Create wishlist</button>
        </form>
        <p class="fm-muted">New wishlists start private — only you can read them.</p>
    </section>

    <?php if ($wishlists === null): ?>
        <p class="fm-muted">Loading wishlists failed. Please try again.</p>
    <?php elseif (($wishlists['rows'] ?? []) === []): ?>
        <p class="fm-muted">No wishlists yet — create your first collection above.</p>
    <?php else: ?>
        <ul class="fm-wishlists__items">
            <?php foreach ($wishlists['rows'] as $wishlist): ?>
                <li class="fm-wishlist">
                    <header class="fm-wishlist__header">
                        <h3>
                            <a href="<?= esc(route_to('engagement-wishlist-view', (int) ($wishlist['id'] ?? 0))) ?>">
                                <?= esc((string) ($wishlist['name'] ?? '')) ?>
                            </a>
                        </h3>
                        <span class="fm-badge<?= ($wishlist['visibility'] ?? '') === 'public' ? ' fm-badge--ok' : '' ?>">
                            <?= esc(ucfirst((string) ($wishlist['visibility'] ?? 'private'))) ?>
                        </span>
                    </header>

                    <div class="fm-wishlist__actions">
                        <form method="post"
                              action="<?= esc(route_to('engagement-wishlist-visibility', (int) ($wishlist['id'] ?? 0))) ?>">
                            <?= csrf_input() ?>
                            <input type="hidden" name="visibility"
                                   value="<?= ($wishlist['visibility'] ?? '') === 'public' ? 'private' : 'public' ?>">
                            <button type="submit" class="fm-btn">
                                <?= ($wishlist['visibility'] ?? '') === 'public' ? 'Make private' : 'Make public collection' ?>
                            </button>
                        </form>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ((int) ($wishlists['totalPages'] ?? 1) > 1): ?>
            <nav class="fm-pagination" aria-label="Wishlist pages">
                <?php for ($p = 1, $pages = (int) ($wishlists['totalPages'] ?? 1); $p <= $pages; $p++): ?>
                    <?php if ($p === (int) ($wishlists['page'] ?? 1)): ?>
                        <span aria-current="page"><?= esc((string) $p) ?></span>
                    <?php else: ?>
                        <a href="<?= esc(site_url('account/wishlists')) ?>?page=<?= esc((string) $p) ?>"><?= esc((string) $p) ?></a>
                    <?php endif; ?>
                <?php endfor; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?= $this->endSection() ?>
