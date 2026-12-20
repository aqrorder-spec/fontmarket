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
