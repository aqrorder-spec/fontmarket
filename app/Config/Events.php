<?php

namespace Config;

use CodeIgniter\Debug\Toolbar\Collectors\Database;
use CodeIgniter\Events\Events;
use CodeIgniter\Exceptions\FrameworkException;
use CodeIgniter\HotReloader\HotReloader;

/*
 * --------------------------------------------------------------------
 * Application Events
 * --------------------------------------------------------------------
 * Events allow you to tap into the execution of the program without
 * modifying or extending core files. This file provides a central
 * location to define your events, though they can always be added
 * at run-time, also, if needed.
 *
 * You create code that can execute by subscribing to events with
 * the 'on()' method. This accepts any form of callable, including
 * Closures, that will be executed when the event is triggered.
 *
 * Example:
 *      Events::on('create', [$myInstance, 'myMethod']);
 */

Events::on('pre_system', static function (): void {
    if (ENVIRONMENT !== 'testing') {
        $value = ini_get('zlib.output_compression');

        if (filter_var($value, FILTER_VALIDATE_BOOLEAN) || (int) $value > 0) {
            throw FrameworkException::forEnabledZlibOutputCompression();
        }

        while (ob_get_level() > 0) {
            ob_end_flush();
        }

        ob_start(static fn ($buffer) => $buffer);
    }

    /*
     * --------------------------------------------------------------------
     * FontMarket module registration.
     * --------------------------------------------------------------------
     * Every installed module registers its services, repository
     * bindings, and domain-event subscriptions here (explicit wiring;
     * see app/Config/Services::registerModules()).
     */
    \Config\Services::registerModules();

    /*
     * --------------------------------------------------------------------
     * ERN-6 production posture guard (external audit P1-3): boot fails
     * closed when the MVP-safe Asset adapters (local-filesystem storage /
     * no-op scanner) are still bound under CI_ENVIRONMENT=production and
     * the owner has not set the explicit FONTMARKET_ACK_UNSAFE_POSTURE
     * acknowledgment — an unsafe posture can never ship silently.
     * --------------------------------------------------------------------
     */
    (new \Common\Boot\ProductionPostureGuard())->assert(ENVIRONMENT);

    /*
     * --------------------------------------------------------------------
     * FM-ST-12 production email posture guard (storefront re-audit
     * 2026-12-26, Batch D remainder): boot fails closed when the
     * transactional email identity is still the RFC 2606 reserved
     * .invalid placeholder (or empty) or the SMTP transport is
     * incomplete under CI_ENVIRONMENT=production — unless the owner
     * acknowledges the deferral via FONTMARKET_ACK_EMAIL_POSTURE (a
     * SEPARATE, independent owner decision from the ERN-6
     * FONTMARKET_ACK_UNSAFE_POSTURE storage/scanner deferral).
     * --------------------------------------------------------------------
     */
    (new \Common\Boot\ProductionEmailConfigurationGuard())->assert(ENVIRONMENT);

    /*
     * --------------------------------------------------------------------
     * Debug Toolbar Listeners.
     * --------------------------------------------------------------------
     * If you delete, they will no longer be collected.
     */
    if (CI_DEBUG && ! is_cli()) {
        Events::on('DBQuery', Database::class . '::collect');
        service('toolbar')->respond();
        // Hot Reload route - for framework use on the hot reloader.
        if (ENVIRONMENT === 'development') {
            service('routes')->get('__hot-reload', static function (): void {
                (new HotReloader())->run();
            });
        }
    }
});

/*
 * --------------------------------------------------------------------
 * PM5-REM-01 (PM-AUD-05 PM5-NOT-01): module registration on the CLI path.
 * --------------------------------------------------------------------
 * pre_system fires in CodeIgniter::run() only — the web entry. Every spark
 * command (the scheduler's cron lines, the Tasks runner) boots without it,
 * so the module service registries and domain-event subscribers were never
 * registered there: the outbox drain, for one, had no subscribers and no
 * processor. pre_command fires inside CLI\Commands::run() before every
 * command — the same dual-entry discipline the spark file uses for the two
 * production guards. registerModules() is idempotent: the Tasks runner
 * executes many commands in ONE process.
 */
Events::on('pre_command', static function (): void {
    \Config\Services::registerModules();
});
