<?php

declare(strict_types=1);

/**
 * Engagement module routes (PRD v2.2 §6.11 ENG; activated per ADR-0026
 * 2026-12-23; CONVENTIONS.md "lowercase dashed URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * ('Engagement' joins its module route list).
 *
 * Route surface (owner instruction route list reconciled against the
 * repository conventions — the codebase carries no PATCH/DELETE routes,
 * every mutation is POST + action subpath; the account area prefix is
 * /account per PRD §11.2 and the product surface is slug-addressed):
 *
 * Public (no session — published reviews + public collections):
 *   GET  /catalog/products/{slug}/reviews        review list + summary
 *   GET  /wishlists/{id}                         public collection view
 *
 * Authenticated buyer (session filter; ownership re-verified per command):
 *   POST /catalog/products/{slug}/reviews        submit review (verified purchase)
 *   POST /reviews/{id}/update                    edit own pending review
 *   POST /reviews/{id}/delete                    soft-delete own review
 *   POST /reviews/{id}/report                    report a review
 *   GET  /account/wishlists                      owner wishlist manager
 *   POST /account/wishlists                      create wishlist
 *   POST /wishlists/items                        add product from the storefront detail form (STOREFRONT FM-ST-07; ids in POST body)
 *   POST /wishlists/{id}/items                   add product (published floor)
 *   POST /wishlists/{id}/items/{productId}/remove remove product
 *   POST /wishlists/{id}/visibility              private/public switch
 *
 * Moderation (session filter; engagement.reviews.moderate re-verified
 * inside every command — the route filter is the session floor):
 *   GET  /admin/reviews                          moderation queue
 *   GET  /admin/reviews/{id}                     review detail + reports
 *   POST /admin/reviews/{id}/moderate            review decision
 *   POST /admin/reviews/{id}/reports             report resolution
 *
 * CSRF posture: the global csrf filter already covers every POST; forms
 * carry csrf_input() (PRD §27.4). Rate limiting (ADR-0020): the three
 * abuse-prone public POST surfaces carry token-bucket filters.
 *
 * @covers ENG-001 ENG-002 ENG-003 ENG-004 ENG-005
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group('catalog/products', ['namespace' => 'Modules\Engagement\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('(:segment)/reviews', 'ReviewController::index/$1', ['as' => 'engagement-product-reviews']);
    $routes->post('(:segment)/reviews', 'ReviewController::store/$1', ['as' => 'engagement-product-review-submit', 'filter' => 'ratelimit:10,60']);
});

$routes->group('reviews', ['filter' => 'session', 'namespace' => 'Modules\Engagement\Presentation'], static function (RouteCollection $routes): void {
    $routes->post('(:num)/update', 'ReviewController::update/$1', ['as' => 'engagement-review-update']);
    $routes->post('(:num)/delete', 'ReviewController::delete/$1', ['as' => 'engagement-review-delete']);
    $routes->post('(:num)/report', 'ReviewController::report/$1', ['as' => 'engagement-review-report', 'filter' => 'ratelimit:10,60']);
});

$routes->group('wishlists', ['namespace' => 'Modules\Engagement\Presentation'], static function (RouteCollection $routes): void {
    // Public collection view (private collections render 404 semantics).
    $routes->get('(:num)', 'WishlistController::view/$1', ['as' => 'engagement-wishlist-view']);
});

$routes->group('wishlists', ['filter' => 'session', 'namespace' => 'Modules\Engagement\Presentation'], static function (RouteCollection $routes): void {
    $routes->post('items', 'WishlistController::addItemForProduct', ['as' => 'engagement-wishlist-add-for-product']);
    $routes->post('(:num)/items', 'WishlistController::addItem/$1', ['as' => 'engagement-wishlist-add-item']);
    $routes->post('(:num)/items/(:num)/remove', 'WishlistController::removeItem/$1/$2', ['as' => 'engagement-wishlist-remove-item']);
    $routes->post('(:num)/visibility', 'WishlistController::setVisibility/$1', ['as' => 'engagement-wishlist-visibility']);
});

$routes->group('account', ['filter' => 'session', 'namespace' => 'Modules\Engagement\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('wishlists', 'WishlistController::index', ['as' => 'engagement-account-wishlists']);
    $routes->post('wishlists', 'WishlistController::create', ['as' => 'engagement-account-wishlists-create']);
});

$routes->group('admin', ['filter' => 'session', 'namespace' => 'Modules\Engagement\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('reviews', 'AdminReviewModerationController::index', ['as' => 'admin-engagement-reviews']);
    $routes->get('reviews/(:num)', 'AdminReviewModerationController::detail/$1', ['as' => 'admin-engagement-review-detail']);
    $routes->post('reviews/(:num)/moderate', 'AdminReviewModerationController::moderate/$1', ['as' => 'admin-engagement-review-moderate']);
    $routes->post('reviews/(:num)/reports', 'AdminReviewModerationController::resolveReport/$1', ['as' => 'admin-engagement-review-resolve-report']);
});
