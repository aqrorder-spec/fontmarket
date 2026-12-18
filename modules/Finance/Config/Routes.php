<?php

declare(strict_types=1);

/**
 * Finance module routes (FIN-003..005; PRD §11.2 creator + admin groups,
 * CONVENTIONS.md "lowercase dashed URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * (explicit wiring — 'Finance' is in its module route list).
 *
 * Creator surface (session filter + CREATOR_SELF_READ + creator scoping in
 * the controller; POST payout request passes FINANCE_PAYOUTS_REQUEST, which
 * the creator group already carries):
 *
 *   GET  /creator/sales          statements + payable summary + payout
 *                                request form + own payout history
 *   POST /creator/sales/payouts  request a payout (own creator id only —
 *                                the creator id resolves from the actor)
 *
 * Admin surface (session filter; FINANCE_LEDGER_READ / APPROVE gates):
 *
 *   GET  /admin/finance                          overview: totals + recent txns
 *   GET  /admin/finance/payouts                  payout requests by status
 *   POST /admin/finance/payouts/{id}/approve     approve (APPROVE permission)
 *   POST /admin/finance/payouts/{id}/process     process (APPROVE permission)
 *   GET  /admin/finance/reconciliation           reconciliation items
 *
 * @covers FIN-003 FIN-004 FIN-005 FIN-006
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group(
    'creator/sales',
    ['filter' => 'session', 'namespace' => 'Modules\Finance\Presentation\Creator'],
    static function (RouteCollection $routes): void {
        $routes->get('', 'SalesController::index', ['as' => 'creator-sales-index']);
        $routes->post('payouts', 'SalesController::requestPayout', ['as' => 'creator-sales-payout-request']);
    },
);

$routes->group(
    'admin/finance',
    ['filter' => 'session', 'namespace' => 'Modules\Finance\Presentation\Admin'],
    static function (RouteCollection $routes): void {
        $routes->get('', 'FinanceController::overview', ['as' => 'admin-finance-overview']);
        $routes->get('payouts', 'FinanceController::payouts', ['as' => 'admin-finance-payouts']);
        $routes->post('payouts/(:num)/approve', 'FinanceController::approve/$1', ['as' => 'admin-finance-payout-approve']);
        $routes->post('payouts/(:num)/process', 'FinanceController::process/$1', ['as' => 'admin-finance-payout-process']);
        $routes->get('reconciliation', 'FinanceController::reconciliation', ['as' => 'admin-finance-reconciliation']);
    },
);
