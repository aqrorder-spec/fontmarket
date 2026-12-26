<?php

declare(strict_types=1);

/**
 * Asset module routes (PRD §11.2 creator area; CONVENTIONS.md).
 *
 * Plain file required by the central aggregator app/Config/Routes.php
 * (explicit wiring, fixed merge order). The creator upload area:
 *
 *   GET  /creator/assets                     asset + version listing
 *   GET  /creator/assets/upload              upload area (form + session
 *                                            progress + recent versions)
 *   POST /creator/assets/upload-intents      initiate a session
 *                                            (PRD §11.2 name)
 *   POST /creator/assets/{id}/complete       complete the upload with the
 *                                            file bytes (PRD §11.2 name;
 *                                            {id} = upload session id)
 *
 * Route group is gated by the Shield session filter; the AUTHORITATIVE
 * permission check (ASSETS_UPLOAD — creator upload area, permission matrix)
 * happens inside each Application use case at the boundary (PRD §27.5
 * rule 5). The download request surface (/me/downloads/...) is NOT routed
 * here — it belongs to the Delivery module (STR-008/009 seam).
 *
 * @covers STR-002 STR-004 STR-006
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group('creator/assets', ['filter' => 'session', 'namespace' => 'Modules\Asset\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('', 'CreatorAssetsController::index', ['as' => 'creator-assets-index']);

    $routes->get('upload', 'CreatorAssetsController::upload', ['as' => 'creator-assets-upload']);
    $routes->post('upload-intents', 'CreatorAssetsController::initiate', ['as' => 'creator-assets-initiate']);

    $routes->get('sessions/(:num)/capability', 'CreatorAssetsController::capability/$1', ['as' => 'creator-assets-capability']);
    $routes->post('sessions/(:num)/complete', 'CreatorAssetsController::complete/$1', ['as' => 'creator-assets-complete']);
});
