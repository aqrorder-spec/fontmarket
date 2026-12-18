<?php

declare(strict_types=1);

/**
 * Notification module routes (PRD §6.13 NOT) — plain file included by the
 * central aggregator app/Config/Routes.php (explicit wiring, fixed merge
 * order; the kernel owner adds the include for this file alongside the other
 * module route files).
 *
 * Route group is gated by the Shield session filter; the authoritative
 * NOTIFICATION_TEMPLATES_MANAGE permission check fires inside the
 * controller boundary (PRD §27.5 rule 5). There are no public/buyer-facing
 * Notification routes: delivery is driven by the outbox drain, not HTTP.
 */

/** @var \CodeIgniter\Router\RouteCollection $routes */

$routes->group(
    'admin/notifications/templates',
    ['filter' => 'session', 'namespace' => 'Modules\Notification\Presentation\Admin'],
    static function ($routes): void {
        $routes->get('', 'TemplatesController::index', ['as' => 'admin-notification-templates']);
        $routes->post('', 'TemplatesController::upsert', ['as' => 'admin-notification-templates-upsert']);
    }
);
