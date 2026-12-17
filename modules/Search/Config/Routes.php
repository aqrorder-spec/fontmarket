<?php

declare(strict_types=1);

/**
 * Search module routes (SRC-001..003; PRD §11.2 storefront/public group,
 * CONVENTIONS.md "lowercase dashed URIs grouped per module").
 *
 * Plain file included by the central aggregator app/Config/Routes.php
 * (explicit wiring — 'Search' is already in its module route list, so no
 * shared-file change is needed).
 *
 * Public surface (no session filter; the use case enforces the
 * CATALOG_PUBLIC_READ permission semantics — guests included):
 *
 *   GET /search            search results page (term + filters + sort + pagination)
 *   GET /search/suggest    typeahead JSON (prefix suggestions, published only)
 *
 * Documented query-string contract (SRC-001/002/003):
 *   q             free-text term (name/family/foundry/tag-adjacent text/description)
 *   classification  serif|sans|mono|display|script|handwriting|variable|other
 *   category      category slug
 *   tag           tag slug
 *   style         font style descriptor
 *   price_min     price lower bound, INT minor units (e.g. 1999 = 19.99)
 *   price_max     price upper bound, INT minor units
 *   sort          relevance (default) | price_asc | price_desc | newest
 *   page          >= 1 (default 1)
 *   perPage       bounded (default 24, max 100 — Common\Pagination\PageRequest)
 *
 * @covers SRC-001 SRC-002 SRC-003
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

$routes->group('search', ['namespace' => 'Modules\Search\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('', 'SearchController::index', ['as' => 'search-results']);
    $routes->get('suggest', 'SearchController::suggest', ['as' => 'search-suggest']);
});
