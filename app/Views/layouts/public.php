<?php
/**
 * Public storefront layout (ViewModel-only data; PRD §27.3).
 * Variables are passed by controllers; defaults keep the layout standalone.
 *
 * @var string $title
 * @var string|null $metaDescription
 * @var array|null $nav capability flags (only: flags, never permission logic)
 */
$title       = $title ?? 'FontMarket';
$metaDescription = $metaDescription ?? null;
$nav         = $nav ?? null;
?>
<!DOCTYPE html>
<html lang="<?= esc(config('App')->defaultLocale) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title) ?> — <?= esc(site_name()) ?></title>
    <?php if ($metaDescription !== null): ?>
    <meta name="description" content="<?= esc($metaDescription) ?>">
    <?php endif; ?>
    <meta name="robots" content="<?= esc($robots ?? 'index,follow') ?>">
    <link rel="stylesheet" href="<?= esc(asset('resources/css/app.css')) ?>">
</head>
<body>
<header class="fm-header">
    <div class="fm-container">
        <a class="fm-logo" href="/"><?= esc(site_name()) ?></a>
        <nav class="fm-nav" aria-label="Primary">
            <a href="/catalog/products">Browse</a>
            <a href="/catalog/collections">Collections</a>
            <a href="/catalog/categories">Categories</a>
            <a href="/blog">Blog</a>
            <a href="/search">Search</a>
            <a href="/account/library">Library</a>
            <a href="/cart">Cart</a>
        </nav>
        <?php if (auth()->loggedIn()): ?>
            <span class="fm-muted"><?= esc(auth()->user()->email) ?></span>
            <form method="post" action="/logout" class="fm-inline-form">
                <?= csrf_input() ?>
                <button type="submit" class="fm-btn fm-btn--ghost">Sign out</button>
            </form>
        <?php else: ?>
            <a class="fm-btn fm-btn--ghost" href="/login">Sign in</a>
        <?php endif; ?>
    </div>
</header>

<main class="fm-container">
<?= $this->renderSection('content') ?>
</main>

<footer class="fm-footer">
    <div class="fm-container">
        <span>© <?= esc(date('Y')) ?> <?= esc(site_name()) ?> — license terms TBD (DEC-001/DEC-013).</span>
    </div>
</footer>

<script src="<?= esc(asset('resources/js/app.js')) ?>"></script>
<script src="<?= esc(asset('resources/js/specimen.js')) ?>"></script>
</body>
</html>
