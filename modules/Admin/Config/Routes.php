<?php

declare(strict_types=1);

/**
 * Admin module routes (PRD §6.14 ADM; REA-MAP §3 module 17).
 *
 * All three surfaces are read-only GETs behind the session filter; every
 * controller additionally gates its permission (ADMIN_AUDIT_READ /
 * ADMIN_USERS_MANAGE / per-tile dashboard flags) inside the controller.
 *
 * Routes: GET /admin (umbrella dashboard), GET /admin/audit (audit
 * viewer), GET /admin/users (users monitor).
 *
 * @var CodeIgniter\Router\RouteCollection $routes
 */

use CodeIgniter\Router\RouteCollection;

$routes->group('admin', ['filter' => 'session', 'namespace' => 'Modules\Admin\Presentation\Admin'], static function ($routes): void {
    // GET '' maps the group root /admin itself (umbrella dashboard).
    $routes->get('', 'DashboardController::index', ['as' => 'admin-dashboard']);
    $routes->get('audit', 'AuditController::index', ['as' => 'admin-audit']);
    $routes->get('users', 'UsersController::index', ['as' => 'admin-users']);
});
