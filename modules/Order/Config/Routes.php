<?php

declare(strict_types=1);

/**
 * Order module routes (PAY-001; PRD §11.2 account group, CONVENTIONS.md
 * "lowercase dashed URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * (explicit wiring — 'Order' is already in its module route list, so no
 * shared-file change is needed).
 *
 * Session-authed buyer surface (AUTH-004: server-side session filter on
 * the account area; the controller additionally enforces
 * ORDERS_SELF_READ and buyer-scoped reads — IDOR discipline):
 *
 *   GET /account/orders               orders index (newest first, paginated)
 *   GET /account/orders/{orderNumber} order detail (items + status timeline;
 *                                     foreign numbers render 404, never data)
 *
 * Cross-module command/JSON surfaces (Checkout/Payment/License/Finance)
 * are service seams, not routes — see Config/Services.php.
 *
 * @covers PAY-001 CHK-003
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group(
    'account/orders',
    ['filter' => 'session', 'namespace' => 'Modules\Order\Presentation\Account'],
    static function (RouteCollection $routes): void {
        $routes->get('', 'OrdersController::index', ['as' => 'orders-index']);
        $routes->get('(:segment)', 'OrdersController::detail/$1', ['as' => 'orders-detail']);
    },
);
