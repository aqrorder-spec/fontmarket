<?php

declare(strict_types=1);

/**
 * Central route aggregator (explicit module wiring).
 *
 * Vendor package routes/filters/services register via their own Registrar
 * discovery (Config\Modules: 'registrars', 'services', 'events' aliases ON;
 * the 'routes' alias is deliberately removed). Module route files are
 * required here explicitly, in a fixed order: public surface first,
 * authenticated areas next, admin last (PRD §11.2 route groups).
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->setAutoRoute(false); // explicit routes only (PRD §9.4)

// --------------------------------------------------------------------
// Health (internal; not public probing surface)
// --------------------------------------------------------------------
$routes->get('healthz', static fn () => service('response')->setStatusCode(200)->setBody('ok'));

// --------------------------------------------------------------------
// Home (temporary welcome page; Catalog module replaces `/` later)
// --------------------------------------------------------------------
$routes->get('/', '\App\Controllers\Home::index');

// --------------------------------------------------------------------
// Module route files (merge order matters)
// --------------------------------------------------------------------
$moduleRoutes = [
    'Identity', 'Creator', 'License', 'Catalog', 'Asset', 'Search',
    'Cart', 'Order', 'Checkout', 'Payment', 'Delivery', 'Finance',
    'Notification', 'Analytics', 'Promotion', 'Engagement', 'Admin',
    'Settings',
];

foreach ($moduleRoutes as $module) {
    $file = ROOTPATH . 'modules/' . $module . '/Config/Routes.php';
    if (is_file($file)) {
        require $file;
    }
}

// --------------------------------------------------------------------
// Fallback 404 (no auto-routing)
// --------------------------------------------------------------------
$routes->set404Override(static function (): string {
    // The framework echoes the closure return value verbatim into the
    // already status-coded 404 response (system/CodeIgniter.php display404
    // does `echo $override(...)`), so this MUST return a string — returning
    // a Response object here fatals with "Object of class ... could not be
    // converted to string".
    return view('storefront/pages/404', ['title' => 'Not found']);
});
