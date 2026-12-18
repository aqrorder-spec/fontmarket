<?php

declare(strict_types=1);

/**
 * License module routes (LIC-001) — plain file included by the central
 * aggregator app/Config/Routes.php (explicit wiring, fixed merge order).
 *
 * Route group is gated by the Shield session filter; the authoritative
 * permission check (ADMIN_SETTINGS_MANAGE, recorded binding — no dedicated
 * license key exists in docs/permission-matrix.md) happens inside each
 * Application use case at the boundary (PRD §27.5 rule 5).
 */

/** @var \CodeIgniter\Router\RouteCollection $routes */

$routes->group(
    'admin/licenses',
    ['filter' => 'session', 'namespace' => 'Modules\License\Presentation'],
    static function ($routes): void {
        $routes->get('', 'AdminTemplatesController::index', ['as' => 'admin-licenses-index']);

        $routes->get('create', 'AdminTemplatesController::create', ['as' => 'admin-licenses-create']);
        $routes->post('store', 'AdminTemplatesController::store', ['as' => 'admin-licenses-store']);

        $routes->get('(:num)/edit', 'AdminTemplatesController::edit/$1', ['as' => 'admin-licenses-edit']);
        $routes->post('(:num)/update', 'AdminTemplatesController::update/$1', ['as' => 'admin-licenses-update']);

        $routes->post('(:num)/deactivate', 'AdminTemplatesController::deactivate/$1', ['as' => 'admin-licenses-deactivate']);
    }
);
