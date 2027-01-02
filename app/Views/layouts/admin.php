<?php
/**
 * Minimal admin layout (CONVENTIONS.md layouts set; PRD §27.3).
 * Own markup (extends nothing). Views pass ViewModel arrays only:
 * capability flags come from the controller, never resolved here.
 *
 * @var string $title
 */
$title = $title ?? 'Admin';
?>
<!DOCTYPE html>
<html lang="<?= esc(config('App')->defaultLocale) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?= esc($title) ?> — <?= esc(site_name()) ?> admin</title>
    <link rel="stylesheet" href="<?= esc(asset('resources/css/app.css')) ?>">
</head>
<body class="fm-admin">
<header class="fm-admin__header">
    <div class="fm-container">
        <a class="fm-logo" href="/admin"><?= esc(site_name()) ?> admin</a>
        <nav class="fm-admin__nav" aria-label="Admin">
            <a href="/admin/moderation/products">Moderation</a>
            <a href="/admin/creators/applications">Creator applications</a>
            <a href="/admin/promotions/coupons">Coupons</a>
            <a href="/admin/content/articles">Content</a>
            <a href="/">View storefront</a>
        </nav>
        <?php if (auth()->loggedIn()): ?>
            <span class="fm-muted"><?= esc(auth()->user()->email) ?></span>
        <?php endif; ?>
    </div>
</header>

<main class="fm-container">
<?= $this->renderSection('content') ?>
</main>
</body>
</html>
