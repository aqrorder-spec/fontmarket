<?php

declare(strict_types=1);

/**
 * Shared presentation helpers (loaded via Config\Autoload::$files).
 * Presentation-only: no business rules, no queries, no permission logic.
 *
 * NOTE: deliberately NO namespace — these are GLOBAL helpers (asset(),
 * money_fmt(), db(), forge()). A namespaced declaration would define
 * Common\db etc. and PHP's unqualified-call global fallback would still
 * miss it (CI 4.7 Common.php defines db_connect(), not db()).
 */

if (! function_exists('db')) {
    /**
     * Database connection helper — CI4 4.7 Common.php defines db_connect()
     * only; the platform tests/_support lanes call db() (PRD conventions).
     * NEEDS_REVIEW: convenience shim; replace with \Config\Database::connect()
     * if it collides with future framework helper naming.
     */
    function db(string $group = 'default')
    {
        return \Config\Database::connect($group);
    }
}

if (! function_exists('forge')) {
    /**
     * Database forge helper (db() companion; tests/_support lanes).
     */
    function forge(string $group = 'default')
    {
        return \Config\Database::forge($group);
    }
}

if (! function_exists('setting')) {
    // codeigniter4/settings does NOT composer-autoload its helper
    // (src/Helpers/setting_helper.php, singular "setting"), but Shield's
    // internals call setting() — load it once here so every lane (web/CLI/
    // phpunit) has the global available.
    $settingHelper = VENDORPATH . 'codeigniter4/settings/src/Helpers/setting_helper.php';
    if (is_file($settingHelper)) {
        require_once $settingHelper;
    }
}

if (! function_exists('auth')) {
    // Shield does not reliably composer-autoload its auth helper. Filters
    // and presentation code call auth()/auth('session'), so load it once here
    // for web, CLI, and PHPUnit bootstraps.
    $authHelper = VENDORPATH . 'codeigniter4/shield/src/Helpers/auth_helper.php';
    if (is_file($authHelper)) {
        require_once $authHelper;
    }
}

if (! function_exists('asset')) {
    /**
     * Vite manifest asset URL (ADR-0003). Falls back to /resources path
     * when the manifest is absent (pre-build dev).
     */
    function asset(string $entry): string
    {
        static $manifest = null;

        $manifestPath = config('App')->viteManifest ?? ROOTPATH . 'public/build/.vite/manifest.json';

        if ($manifest === null && is_file($manifestPath)) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true) ?: [];
        }

        $file = $manifest[$entry]['file'] ?? null;

        return $file === null ? '/resources/' . $entry : '/build/' . $file;
    }
}

if (! function_exists('money_fmt')) {
    /**
     * Renders Common\Money\Money (or minor+currency) for display only.
     */
    function money_fmt(\Common\Money\Money $money): string
    {
        return $money->toDecimalString() . ' ' . $money->currency;
    }
}

if (! function_exists('csrf_input')) {
    /**
     * Hidden CSRF token input (form helper fallback if not loaded).
     */
    function csrf_input(): string
    {
        return '<input type="hidden" name="' . csrf_token() . '" value="' . csrf_hash() . '">';
    }
}
