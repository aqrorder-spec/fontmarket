<?php

declare(strict_types=1);

/**
 * Creator module routes (PRD §11.2 route groups; CONVENTIONS.md).
 *
 * Plain file required by app/Config/Routes.php with $routes in scope:
 *   /creators/{slug}              public store page (no filter)
 *   /creator/apply|store|payout    creator area (session)
 *   /admin/creators/...            decision queue (session; permission
 *                                  checked authoritatively in the use case)
 *
 * @covers CRT-001 CRT-002 CRT-003 CRT-004 CRT-005
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// --------------------------------------------------------------------
// Public store page (CRT-002): /creators/{slug} — guests included.
// --------------------------------------------------------------------
$routes->group('creators', ['namespace' => 'Modules\Creator\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('(:segment)', 'PublicStoreController::show/$1');
});

// --------------------------------------------------------------------
// Creator area (session). Ownership is re-verified per use case (CRT-004).
// --------------------------------------------------------------------
$routes->group('creator', ['filter' => 'session', 'namespace' => 'Modules\Creator\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('apply', 'ApplyController::form');
    $routes->post('apply', 'ApplyController::submit');

    $routes->get('store', 'StoreController::form');
    $routes->post('store', 'StoreController::save');

    $routes->get('payout', 'PayoutProfileController::form');
    $routes->post('payout', 'PayoutProfileController::save');
});

// --------------------------------------------------------------------
// Admin decisions (CRT-003). Session-filtered; the authoritative
// creator.applications.decide permission check lives in the use case.
// --------------------------------------------------------------------
$routes->group('admin/creators', ['filter' => 'session', 'namespace' => 'Modules\Creator\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('applications', 'AdminDecisionsController::index');
    $routes->post('applications/(:num)/decision', 'AdminDecisionsController::decide/$1');
});
