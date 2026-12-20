<?php

declare(strict_types=1);

/**
 * Analytics module routes (PRD §6.12 ANA; admin area group per
 * CONVENTIONS.md "lowercase dashed URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * (explicit wiring — 'Analytics' must be in the aggregator's module
 * route list; that shared-file registration is kernel wiring this module
 * never performs itself. Search's routes file documents the same
 * contract.)
 *
 *   GET /admin/analytics             event counts + daily-series dashboard
 *   GET /admin/analytics/funnel      funnel report (Phase-6 "Analytics funnel dan report"; ?days clamped [7,90])
 *
 * Gate: session filter (guests are redirected to login) + ANALYTICS_READ
 * inside the controller (finance/admin dashboards, PRD §6.12).
 *
 * @covers ANA-004
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group(
    'admin/analytics',
    ['filter' => 'session', 'namespace' => 'Modules\Analytics\Presentation'],
    static function (RouteCollection $routes): void {
        $routes->get('', 'Admin\DashboardController::index', ['as' => 'admin-analytics-dashboard']);
        $routes->get('funnel', 'Admin\FunnelReportController::index', ['as' => 'admin-analytics-funnel']);
    },
);
