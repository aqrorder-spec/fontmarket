<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Public collections storefront (CAT-009; PRD §11.2 /public group):
 *
 *   GET /catalog/collections          visible collections + published counts
 *   GET /catalog/collections/{slug}   visible collection detail — the
 *                                     ordered PUBLISHED product cards
 *
 * Fully public (no session filter): collection reads are the public grant,
 * and the query service resolves visibility (hidden collections never
 * resolve) and the published-only product projection — nothing to
 * re-check here (CAT-009 acceptance: recommendations never expose
 * unpublished products).
 *
 * @covers CAT-009
 */
final class PublicCollectionsController extends Controller
{
    public function index(): string
    {
        $collections = service('collectionsQuery')->listVisible();

        return view('storefront/catalog/collections', [
            'title'       => 'Font collections',
            'collections' => $collections,
        ]);
    }

    /**
     * @return ResponseInterface|string
     */
    public function show(string $slug): ResponseInterface | string
    {
        $payload = service('collectionsQuery')->findVisibleBySlug($slug);

        if ($payload === null) {
            return $this->response
                ->setStatusCode(404)
                ->setBody(view('storefront/pages/404', ['title' => 'Collection not found']));
        }

        return view('storefront/catalog/collection_detail', [
            'title'       => (string) $payload['collection']['title'],
            'collection'  => $payload['collection'],
            'products'   => $payload['products'],
        ]);
    }
}
