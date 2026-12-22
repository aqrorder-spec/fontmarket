<?php

declare(strict_types=1);

/**
 * Delivery module routes (STR-008/STR-009) — plain file included by the
 * central aggregator app/Config/Routes.php (explicit wiring, fixed merge
 * order — License module pattern).
 *
 * PRD §11.2 analogue: POST /me/downloads/{entitlementId} (the buyer-facing
 * download request surface, anchored under the account area as
 * account/downloads/{entitlementId}).
 *
 * The STR-008/STR-009 posture of these two routes:
 *   POST {entitlementId}        — the download request: authorize
 *                                  entitlement -> evaluate policy -> issue
 *                                  temporary access -> record result; a
 *                                  presigned adapter redirects to the
 *                                  short-TTL URL, otherwise the flow
 *                                  continues through the proxied stream.
 *   GET {entitlementId}/latest  — the proxied stream: redeems the BUYER'S
 *                                  latest still-issued grant for the
 *                                  entitlement and streams the bytes with
 *                                  per-request validation (download-proxy
 *                                  posture — PRD §6.8 recommendation for
 *                                  strict one-time/revocable delivery).
 *
 * The stream route is deliberately keyed by entitlementId + the
 * session-scoped buyer, NOT by grant ref: a grant-ref-keyed public URL
 * would make knowing the ref enough (invariant 8 violation) — the
 * ref-keyed shape from the initial sketch was superseded by this
 * session-scoped design.
 *
 * Route groups are gated by the Shield session filter; the authoritative
 * permission check (Permissions::DOWNLOADS_REQUEST) fires inside the
 * application command at the boundary (PRD §27.5 rule 5).
 */

/** @var \CodeIgniter\Router\RouteCollection $routes */

$routes->group(
    'account/downloads',
    ['filter' => 'session', 'namespace' => 'Modules\Delivery\Presentation'],
    static function ($routes): void {
        // Rate limited per PRD §14.1 "sensitive actions" (session-13
        // security harness): 20 grant requests / 60 s per entitlement path
        // (each (:num) path holds its own bucket).
        $routes->post('(:num)', 'DownloadsController::request/$1', ['as' => 'delivery-request', 'filter' => 'ratelimit:20,60']);

        $routes->get('(:num)/latest', 'DownloadsController::stream/$1', ['as' => 'delivery-stream']);
    }
);
