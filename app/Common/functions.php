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
     *
     * IMPORTANT: the default is NULL, not 'default'. \Config\Database::connect()
     * resolves null to Config\Database::$defaultGroup, which is 'tests'
     * (SQLite lane) under ENVIRONMENT=testing and 'default' (MySQL) in
     * production. Passing the literal group 'default' would FORCE MySQL even
     * during phpunit (the 2026-12-18 CI audit root cause: staging wrote to
     * MySQL while guards/forge wrote to SQLite).
     */
    function db(?string $group = null)
    {
        return \Config\Database::connect($group);
    }
}

if (! function_exists('forge')) {
    /**
     * Database forge helper (db() companion; tests/_support lanes).
     * NULL default follows Config\Database::$defaultGroup — same rationale
     * as db(): literal 'default' would force the MySQL lane under phpunit.
     */
    function forge(?string $group = null)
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
     * Vite manifest asset URL (ADR-0003). Entries are written relative to
     * the resources/ root ('resources/css/app.css' or 'css/app.css' alike):
     * the Vite manifest is keyed without that root. Falls back to the
     * /resources path when the manifest is absent (pre-build dev).
     */
    function asset(string $entry): string
    {
        static $manifest = null;

        $manifestPath = config('App')->viteManifest ?? ROOTPATH . 'public/build/.vite/manifest.json';

        if ($manifest === null && is_file($manifestPath)) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true) ?: [];
        }

        $key  = preg_replace('@\Aresources/@', '', $entry) ?? $entry;
        $file = $manifest[$key]['file'] ?? null;

        return $file === null ? '/resources/' . $key : '/build/' . $file;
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

if (! function_exists('site_name')) {
    /**
     * Marketplace display name (SET-001 wave 4; PRD §13.2
     * Marketplace.siteName — "used in page titles, emails and the
     * storefront header") read through the Settings module's typed
     * service; env key ('app.siteName') remains the bootstrap fallback
     * (pre-store boot, CLI, or a settings outage degrades to the
     * documented default instead of failing a page render).
     * Presentation-only: no business rules, no queries beyond the seam.
     */
    function site_name(): string
    {
        try {
            $name = \Modules\Settings\Config\Services::settingsService()->siteName();

            if (is_string($name) && $name !== '') {
                return $name;
            }
        } catch (\Throwable $failure) {
            // Fall through to the env/default posture.
        }

        return (string) (env('app.siteName', 'FontMarket'));
    }
}
