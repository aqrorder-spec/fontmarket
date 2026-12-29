<?php

declare(strict_types=1);

/**
 * Checkout module routes (CHK-001..004; PRD §11.2 authenticated area,
 * CONVENTIONS.md "lowercase dashed URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * (explicit wiring — 'Checkout' is already in its module route list, so
 * no shared-file change is needed).
 *
 * Authenticated surface (session filter — Shield session alias, Cart/
 * Order group pattern; ownership re-verified per use case; guest checkout
 * is NOT implemented — CHK-005 TBD, DEC-009 deviation: authenticated
 * only):
 *
 *   POST /checkout/sessions                 initiate from the cart   (checkout-start)
 *   POST /checkout/sessions/{ref}/confirm   place order + pay handoff (checkout-confirm)
 *   POST /checkout/sessions/{ref}/coupon     apply a coupon code     (checkout-coupon-apply)
 *   POST /checkout/sessions/{ref}/coupon/remove  detach coupon        (checkout-coupon-remove)
 *   POST /checkout/sessions/{ref}/abandon   buyer-initiated abandon  (checkout-abandon)
 *   GET  /checkout/{ref}                    session landing page      (checkout-show)
 *   GET  /checkout/{ref}/return             provider return landing   (checkout-return)
 *
 * CSRF posture: the global csrf filter (Config\Filters globals; webhooks
 * excepted) already covers every POST — forms carry csrf_input() (PRD
 * §27.4; no extra route-level filter needed).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group('checkout', ['filter' => 'session', 'namespace' => 'Modules\Checkout\Presentation'], static function (RouteCollection $routes): void {
    // POST /checkout/sessions — initiate (PRD §11.2 exact path).
    $routes->post('sessions', 'CheckoutController::start', ['as' => 'checkout-start']);

    // POST /checkout/sessions/{ref}/confirm — confirm (PRD §11.2 exact path).
    // Rate limited per PRD §14.1 "sensitive actions" (session-13 security
    // harness): 10 confirms / 60 s (double-submit protection beyond the
    // session-state machine).
    $routes->post('sessions/(:segment)/confirm', 'CheckoutController::confirm/$1', ['as' => 'checkout-confirm', 'filter' => 'ratelimit:10,60']);

    // POST /checkout/sessions/{ref}/coupon — apply a coupon to the session
    // (PRD §6.10 MKT; server-side validation through the frozen Promotion
    // seam — the session page form posts the typed code here).
    // PM5-REM-02 (PM-AUD-05 PM5-PRO-04b): the apply route carries the
    // confirm route's rate limit (10 / 60 s) — an unthrottled apply route
    // lets a buyer enumerate coupon codes at network speed.
    $routes->post('sessions/(:segment)/coupon', 'CheckoutController::applyCoupon/$1', ['as' => 'checkout-coupon-apply', 'filter' => 'ratelimit:10,60']);

    // POST /checkout/sessions/{ref}/coupon/remove — detach the coupon.
    $routes->post('sessions/(:segment)/coupon/remove', 'CheckoutController::removeCoupon/$1', ['as' => 'checkout-coupon-remove']);

    // POST /checkout/sessions/{ref}/abandon — buyer-initiated abandon
    // (same /sessions/{ref}/action shape as confirm).
    $routes->post('sessions/(:segment)/abandon', 'CheckoutController::abandon/$1', ['as' => 'checkout-abandon']);

    // GET /checkout/{ref} — session landing page (return target for the
    // cart's checkout button and the post-abandon redirect).
    $routes->get('(:segment)', 'CheckoutController::show/$1', ['as' => 'checkout-show']);

    // GET /checkout/{ref}/return — provider return landing (the payment
    // returnUrl; browser redirects are NOT proof of payment — the page
    // reads the payment-side status through the seam, PRD §6.6). PAY-005
    // wave 4: the landing additionally triggers the server-side capture
    // for the order's pending attempt (opportunistic; the webhook lane
    // stays authoritative — see CheckoutController::return).
    $routes->get('(:segment)/return', 'CheckoutController::return/$1', ['as' => 'checkout-return']);
});
