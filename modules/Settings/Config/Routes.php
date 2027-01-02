<?php

declare(strict_types=1);

/**
 * Settings module routes (PRD §6.14 SET tail, §13.2) — plain file included
 * by the central aggregator app/Config/Routes.php (explicit wiring, fixed
 * merge order; the kernel owner adds the include for this file alongside
 * the other module route files).
 *
 * Route group is gated by the Shield session filter; the authoritative
 * ADMIN_SETTINGS_MANAGE permission check fires inside the controller
 * boundary (PRD §27.5 rule 5). There are no buyer-facing Settings routes.
 */

/** @var \CodeIgniter\Router\RouteCollection $routes */

$routes->group(
    'admin/settings',
    ['filter' => 'session', 'namespace' => 'Modules\Settings\Presentation'],
    static function ($routes): void {
        $routes->get('', 'Admin\SettingsController::index', ['as' => 'settings-index']);
        $routes->post('', 'Admin\SettingsController::update', ['as' => 'settings-update']);

        // D28-MOM-SURFACE-01: the operating-mode machine's HTTP half —
        // the page read gates on ADMIN_SETTINGS_MANAGE; each action's own
        // command re-checks its authoritative permission (maker-checker:
        // request vs approve are separate). The mode VERDICT itself is
        // an owner gate — this surface only operates the machine.
        $routes->get('mode', 'Admin\AdminOperatingModeController::index', ['as' => 'settings-mode-index']);
        $routes->post('mode/request', 'Admin\AdminOperatingModeController::request', ['as' => 'settings-mode-request']);
        $routes->post('mode/(:num)/cancel', 'Admin\AdminOperatingModeController::cancel/$1', ['as' => 'settings-mode-cancel']);
        $routes->post('mode/(:num)/approve', 'Admin\AdminOperatingModeController::approve/$1', ['as' => 'settings-mode-approve']);
        $routes->post('mode/(:num)/execute', 'Admin\AdminOperatingModeController::execute/$1', ['as' => 'settings-mode-execute']);
    }
);
