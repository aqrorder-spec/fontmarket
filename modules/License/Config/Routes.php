<?php

declare(strict_types=1);

/**
 * License module routes (LIC-001, LIC-004..006) — plain file included by the
 * central aggregator app/Config/Routes.php (explicit wiring, fixed merge
 * order).
 *
 * Route groups are gated by the Shield session filter; the authoritative
 * permission check (recorded binding — no dedicated license key exists in
 * docs/permission-matrix.md) happens inside each application use case at
 * the boundary (PRD §27.5 rule 5).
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

// --------------------------------------------------------------------
// Buyer purchase library (LIC-004/006): session-gated account surface.
// The authoritative ENTITLEMENTS_SELF_READ check + buyer scoping
// (ActorContext userId) live in the controller/query boundary; IDOR is
// impossible by construction (queries are buyer-scoped, unknown ids
// render 404).
// --------------------------------------------------------------------

$routes->group(
    'account/library',
    ['filter' => 'session', 'namespace' => 'Modules\License\Presentation\Account'],
    static function ($routes): void {
        $routes->get('', 'LibraryController::index', ['as' => 'library-index']);
        $routes->get('(:num)', 'LibraryController::detail/$1', ['as' => 'library-detail']);
        $routes->get('(:num)/receipt', 'LibraryController::receipt/$1', ['as' => 'library-receipt']);
    }
);
