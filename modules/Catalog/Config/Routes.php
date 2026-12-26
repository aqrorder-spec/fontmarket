<?php

declare(strict_types=1);

/**
 * Catalog module routes (PRD §11.2 route groups; CONVENTIONS.md).
 *
 * Plain file required by the central aggregator app/Config/Routes.php
 * (explicit wiring, fixed merge order — $routes in scope).
 *
 * Groups (PRD §11.2):
 *   /catalog                     public storefront (no filter; guests read)
 *   /creator/products...        creator area (session; ownership re-verified
 *                               per use case — IDOR, CAT-004 sibling rule)
 *   /admin/moderation/products  moderation decisions (session; authoritative
 *                               MODERATION_PRODUCTS_* checks in the use cases)
 *   /admin/catalog/...          admin taxonomy + version history (session;
 *                               CATALOG_TAXONOMY_MANAGE checks in use cases)
 *
 * @covers CAT-001 CAT-002 CAT-003 CAT-004 CAT-005 CAT-006 CAT-007 CAT-008 CAT-009
 */

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */

// --------------------------------------------------------------------
// Public storefront (CAT-007: published-only reads; guests included).
//
// Storefront root (STOREFRONT FM-ST-01): the catalog listing IS the
// marketplace landing — the SAME published-products page served at
// /catalog/products (guests read; CAT-007 published-only). Route-level
// 'namespace' option (CI 4.7 RouteCollection::create prepends
// options['namespace'] when the handler carries none) — no app-side
// stand-in controller. The maintenance filter's '' URI pattern keeps
// the root gated; the central aggregator's temporary welcome route is
// retired by this registration.
// --------------------------------------------------------------------
$routes->get('/', 'PublicCatalogController::index', ['as' => 'storefront-home', 'namespace' => 'Modules\Catalog\Presentation']);

$routes->group('catalog', ['namespace' => 'Modules\Catalog\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('products', 'PublicCatalogController::index', ['as' => 'catalog-products-index']);
    $routes->get('products/(:segment)', 'PublicCatalogController::show/$1', ['as' => 'catalog-products-show']);
    $routes->get('categories', 'PublicCatalogController::categories', ['as' => 'catalog-categories-index']);

    // CAT-009: public platform-curated collections (published-only reads).
    $routes->get('collections', 'PublicCollectionsController::index', ['as' => 'catalog-collections-index']);
    $routes->get('collections/(:segment)', 'PublicCollectionsController::show/$1', ['as' => 'catalog-collections-show']);

    // §6.12 specimen interaction beacon (CAT-005 engagement side): POST
    // only; CSRF validated by the global filter (the page embeds the
    // session-stable hash — Security::$tokenRandomize = false); the
    // controller whitelists product_id + control kind. Rate limited per
    // SECURITY-HARNESS layer F (session-13): 30 beacons / 60 s.
    $routes->post('specimens/interaction', 'SpecimenController::interaction', ['as' => 'catalog-specimens-interaction', 'filter' => 'ratelimit:30,60']);
});

// --------------------------------------------------------------------
// Creator area (CAT-001/002/004/006: drafts CRUD, styles, metadata,
// pricing, submit). Session-filtered; every write use case re-verifies
// CATALOG_PRODUCTS_MANAGE + ownership of the product.
// --------------------------------------------------------------------
$routes->group('creator/products', ['filter' => 'session', 'namespace' => 'Modules\Catalog\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('', 'CreatorProductsController::index', ['as' => 'creator-products-index']);
    $routes->get('new', 'CreatorProductsController::create', ['as' => 'creator-products-new']);
    $routes->post('', 'CreatorProductsController::store', ['as' => 'creator-products-store']);

    $routes->get('(:num)/edit', 'CreatorProductsController::edit/$1', ['as' => 'creator-products-edit']);
    $routes->post('(:num)/update', 'CreatorProductsController::update/$1', ['as' => 'creator-products-update']);
    $routes->post('(:num)/taxonomy', 'CreatorProductsController::taxonomy/$1', ['as' => 'creator-products-taxonomy']);
    $routes->post('(:num)/submit', 'CreatorProductsController::submit/$1', ['as' => 'creator-products-submit']);
    $routes->post('(:num)/publish', 'CreatorProductsController::publish/$1', ['as' => 'creator-products-publish']);
    $routes->post('(:num)/archive', 'CreatorProductsController::archive/$1', ['as' => 'creator-products-archive']);

    // Font styles (CAT-002): add / remove / reorder.
    $routes->post('(:num)/styles/add', 'CreatorFontStylesController::add/$1', ['as' => 'creator-products-style-add']);
    $routes->post('(:num)/styles/reorder', 'CreatorFontStylesController::reorder/$1', ['as' => 'creator-products-style-reorder']);
    $routes->post('(:num)/styles/(:num)/remove', 'CreatorFontStylesController::remove/$1/$2', ['as' => 'creator-products-style-remove']);

    // Glyph/language metadata (CAT-004) and pricing + license options (CAT-006).
    $routes->post('(:num)/metadata', 'CreatorFontMetadataController::save/$1', ['as' => 'creator-products-metadata']);
    $routes->post('(:num)/pricing', 'CreatorProductPricingController::save/$1', ['as' => 'creator-products-pricing']);
});

// --------------------------------------------------------------------
// Moderation queue + decisions (CAT-007). Session-filtered; the
// authoritative MODERATION_PRODUCTS_DECIDE / _SUSPEND checks live in the
// use cases (RBAC-REQ-03).
// --------------------------------------------------------------------
$routes->group('admin/moderation/products', ['filter' => 'session', 'namespace' => 'Modules\Catalog\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('', 'AdminModerationController::index', ['as' => 'admin-moderation-products']);

    $routes->post('(:num)/pickup', 'AdminModerationController::pickup/$1', ['as' => 'admin-moderation-pickup']);
    $routes->post('(:num)/approve', 'AdminModerationController::approve/$1', ['as' => 'admin-moderation-approve']);
    $routes->post('(:num)/reject', 'AdminModerationController::reject/$1', ['as' => 'admin-moderation-reject']);
    $routes->post('(:num)/request-changes', 'AdminModerationController::requestChanges/$1', ['as' => 'admin-moderation-request-changes']);
    $routes->post('(:num)/suspend', 'AdminModerationController::suspend/$1', ['as' => 'admin-moderation-suspend']);
    $routes->post('(:num)/resolve', 'AdminModerationController::resolve/$1', ['as' => 'admin-moderation-resolve']);
});

// --------------------------------------------------------------------
// Admin catalog: taxonomy management (CAT-003) + version history view
// (CAT-008). Session-filtered; authoritative permission checks live in
// the use cases / read controllers.
// --------------------------------------------------------------------
$routes->group('admin/catalog', ['filter' => 'session', 'namespace' => 'Modules\Catalog\Presentation'], static function (RouteCollection $routes): void {
    $routes->get('taxonomy', 'AdminTaxonomyController::index', ['as' => 'admin-catalog-taxonomy']);
    $routes->post('taxonomy/categories', 'AdminTaxonomyController::storeCategory', ['as' => 'admin-catalog-taxonomy-category-store']);
    $routes->post('taxonomy/categories/(:num)', 'AdminTaxonomyController::updateCategory/$1', ['as' => 'admin-catalog-taxonomy-category-update']);
    $routes->post('taxonomy/tags', 'AdminTaxonomyController::storeTag', ['as' => 'admin-catalog-taxonomy-tag-store']);
    $routes->post('taxonomy/tags/(:num)', 'AdminTaxonomyController::updateTag/$1', ['as' => 'admin-catalog-taxonomy-tag-update']);

    $routes->get('products/(:num)/versions', 'AdminProductVersionsController::index/$1', ['as' => 'admin-catalog-product-versions']);

    // CAT-009: collection curation (CATALOG_COLLECTIONS_MANAGE in the use cases).
    $routes->get('collections', 'AdminCollectionsController::index', ['as' => 'admin-catalog-collections']);
    $routes->post('collections', 'AdminCollectionsController::store', ['as' => 'admin-catalog-collections-store']);
    $routes->post('collections/(:num)', 'AdminCollectionsController::update/$1', ['as' => 'admin-catalog-collections-update']);
    $routes->post('collections/(:num)/delete', 'AdminCollectionsController::delete/$1', ['as' => 'admin-catalog-collections-delete']);
    $routes->post('collections/(:num)/products', 'AdminCollectionsController::attach/$1', ['as' => 'admin-catalog-collections-attach']);
    $routes->post('collections/(:num)/products/(:num)/remove', 'AdminCollectionsController::detach/$1/$2', ['as' => 'admin-catalog-collections-detach']);
});
