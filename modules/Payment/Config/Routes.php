<?php

declare(strict_types=1);

/**
 * Payment module routes (PAY-002/PAY-003; PRD §11.2 server-to-server
 * group; CONVENTIONS.md "lowercase dashed URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * (explicit wiring — 'Payment' is already in its module route list, so
 * no shared-file change is needed).
 *
 * Webhook surface (no session filter — server-to-server; CSRF is
 * already globally exempted for 'webhooks/*' in Config\Filters):
 *
 *   POST /webhooks/payments/{provider}   provider webhook entry
 *                                         (signature-verified by the
 *                                         adapter, PAY-003)
 *
 * Sandbox surface (fake-provider stand-in, SANDBOX/NEEDS_REVIEW —
 * local flows + feature-test lane only; ADR-0027/PAY-007: registered
 * ONLY outside production — under production these routes do not
 * exist at all (404), the fake posture is refused at boot by the
 * ProductionPostureGuard):
 *
 *   GET  /webhooks/fake/pay-sandbox            hosted-page stand-in
 *   POST /webhooks/fake/pay-sandbox-trigger    simulated webhook dispatch
 *
 * @covers PAY-002 PAY-003 PAY-004 (ADR-0027 sandbox gating)
 */

use CodeIgniter\Router\RouteCollection;
use Modules\Payment\Config\PaymentRules;

/** @var RouteCollection $routes */

$routes->group('webhooks/payments', ['namespace' => 'Modules\Payment\Presentation'], static function (RouteCollection $routes): void {
    $routes->post('(:segment)', 'WebhookController::handle/$1', ['as' => 'payment-webhook']);
});

// ADR-0027 (audit PAY-007): the fake sandbox surface exists ONLY
// outside production. Raw environment resolution (superglobals +
// process) so this file requires no framework helper at
// route-collection time; the real webhook surface above stays
// environment-independent.
if (PaymentRules::bootEnvironment() !== 'production') {
    $routes->group('webhooks/fake', ['namespace' => 'Modules\Payment\Presentation'], static function (RouteCollection $routes): void {
        $routes->get('pay-sandbox', 'SandboxController::index', ['as' => 'payment-sandbox']);
        $routes->post('pay-sandbox-trigger', 'SandboxController::trigger', ['as' => 'payment-sandbox-trigger']);
    });
}
