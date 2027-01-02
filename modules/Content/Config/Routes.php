<?php

declare(strict_types=1);

/**
 * Content module routes (D05-BUILD-01; PRD §11.2 public group).
 *
 * Plain file required by the central aggregator app/Config/Routes.php
 * (explicit wiring, fixed merge order — $routes in scope).
 *
 * Public storefront (no filter; guests read — the query service
 * resolves the CNT-001 deterministic visibility gate):
 *   GET /blog            published articles, newest-first (bounded 500)
 *   GET /blog/{slug}     published article detail (typed 404)
 *
 * The admin/write HTTP surface rides a later batch (the command API +
 * CONTENT_ARTICLES_MANAGE exist; recorded in
 * docs/plans/2027-01-02-d05-content-mvp-build.md §1, never silently
 * dropped).
 *
 * @covers CNT-001 CNT-002
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group('blog', ['namespace' => 'Modules\Content\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('', 'BlogController::index', ['as' => 'blog-index']);
    $routes->get('(:segment)', 'BlogController::show/$1', ['as' => 'blog-show']);
});

// --------------------------------------------------------------------
// Admin write surface (D05-BUILD-02 — the D05-BUILD-01 plan §1's own
// staged follow-up; session filter + CONTENT_ARTICLES_MANAGE in every
// command; DEC-021 stays OPEN — one manage permission, flat CRUD).
// --------------------------------------------------------------------
$routes->group('admin/content', ['filter' => 'session', 'namespace' => 'Modules\Content\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('articles', 'AdminArticlesController::index', ['as' => 'admin-content-articles']);
    $routes->post('articles', 'AdminArticlesController::store', ['as' => 'admin-content-articles-store']);
    $routes->post('articles/(:num)', 'AdminArticlesController::update/$1', ['as' => 'admin-content-articles-update']);
    $routes->post('articles/(:num)/publish', 'AdminArticlesController::publish/$1', ['as' => 'admin-content-articles-publish']);
    $routes->post('articles/(:num)/unpublish', 'AdminArticlesController::unpublish/$1', ['as' => 'admin-content-articles-unpublish']);
});
