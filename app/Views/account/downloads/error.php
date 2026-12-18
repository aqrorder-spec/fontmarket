<?php

declare(strict_types=1);

/**
 * Delivery error state (STR-008/STR-009 — denied/error unified): a stable,
 * non-leaky message for download denials and delivery failures; the
 * reason tokens (no_entitlement / limit_reached / ...) stay server-side.
 *
 * ViewModel-only variables: title, message, backUrl. esc() everywhere.
 */

$title   = $title ?? 'Download unavailable';
$message = $message ?? 'The download is not available.';
$backUrl = $backUrl ?? '/account/library';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc($title) ?></title>
</head>
<body>
    <main class="container">
        <h1><?= esc($title) ?></h1>
        <p><?= esc($message) ?></p>
        <p><a href="<?= esc($backUrl) ?>">Back to your library</a></p>
    </main>
</body>
</html>
