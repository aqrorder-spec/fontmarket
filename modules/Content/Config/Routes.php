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
