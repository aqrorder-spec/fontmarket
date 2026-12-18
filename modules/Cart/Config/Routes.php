<?php

declare(strict_types=1);

/**
 * Cart module routes (CHK-001..005; PRD §11.2 authenticated area,
 * CONVENTIONS.md "lowercase dashed URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * (explicit wiring — 'Cart' is already in its module route list, so no
 * shared-file change is needed).
 *
 * Authenticated surface (session filter — Shield session alias, Creator/
 * Identity group pattern; ownership re-verified per use case):
 *
 *   GET  /cart                      cart view (route name cart-view)
 *   POST /cart/items                add item            (cart-add-item)
 *   POST /cart/items/{id}/quantity  update quantity     (cart-update-item)
 *   POST /cart/items/{id}/remove    remove one item     (cart-remove-item)
 *   POST /cart/clear                empty the cart      (cart-clear)
 *
 * CSRF posture: the global csrf filter (Config\Filters globals; webhooks
 * excepted) already covers every POST — forms carry csrf_input() (PRD
 * §27.4; no extra route-level filter needed).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004 CHK-005
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group('cart', ['filter' => 'session', 'namespace' => 'Modules\Cart\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('', 'CartController::index', ['as' => 'cart-view']);
    $routes->post('items', 'CartController::addItem', ['as' => 'cart-add-item']);
    $routes->post('items/(:num)/quantity', 'CartController::updateItemQuantity/$1', ['as' => 'cart-update-item']);
    $routes->post('items/(:num)/remove', 'CartController::removeItem/$1', ['as' => 'cart-remove-item']);
    $routes->post('clear', 'CartController::clear', ['as' => 'cart-clear']);
});
