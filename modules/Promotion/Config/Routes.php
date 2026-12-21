<?php

declare(strict_types=1);

/**
 * Promotion module routes (PRD §6.10 MKT; approved Phase-6 batch
 * 2026-12-21; PRD §11.2 admin area, CONVENTIONS.md "lowercase dashed
 * URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * ('Promotion' joins its module route list — see app/Config/Modules.php).
 *
 * Admin surface (session filter; PROMOTIONS_COUPONS_MANAGE re-verified
 * inside every command — the route filter is the session floor, the
 * authorizer is the permission floor):
 *
 *   GET  /admin/promotions/coupons                        list + create form
 *   POST /admin/promotions/coupons                        create
 *   POST /admin/promotions/coupons/{id}                   update rules
 *   POST /admin/promotions/coupons/{id}/activate          lifecycle
 *   POST /admin/promotions/coupons/{id}/deactivate        lifecycle
 *   GET  /admin/promotions/coupons/{id}/redemptions       usage ledger
 *
 * The BUYER-side coupon lane lives in the Checkout module (POST
 * /checkout/sessions/{ref}/coupon + /remove) — the session page owns
 * that surface.
 *
 * CSRF posture: the global csrf filter already covers every POST; forms
 * carry csrf_input() (PRD §27.4).
 *
 * @covers MKT-001 MKT-002
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group('admin/promotions', ['filter' => 'session', 'namespace' => 'Modules\Promotion\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('coupons', 'AdminCouponsController::index', ['as' => 'admin-promotions-coupons']);
    $routes->post('coupons', 'AdminCouponsController::store', ['as' => 'admin-promotions-coupons-store']);
    $routes->post('coupons/(:num)', 'AdminCouponsController::update/$1', ['as' => 'admin-promotions-coupons-update']);
    $routes->post('coupons/(:num)/activate', 'AdminCouponsController::activate/$1', ['as' => 'admin-promotions-coupons-activate']);
    $routes->post('coupons/(:num)/deactivate', 'AdminCouponsController::deactivate/$1', ['as' => 'admin-promotions-coupons-deactivate']);
    $routes->get('coupons/(:num)/redemptions', 'AdminCouponsController::redemptions/$1', ['as' => 'admin-promotions-coupons-redemptions']);
});
