<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Pagination\PageRequest;

/**
 * Public catalog storefront (CAT-003/005/007; PRD §11.2 /public group):
 *
 *   GET /catalog/products          published listing with filters
 *   GET /catalog/products/{slug}   published product detail + specimen
 *   GET /catalog/categories        active categories for filter UI
 *
 * Fully public (no session filter): CATALOG_PUBLIC_READ is granted to
 * guests by the authorization model, and the query services resolve
 * visibility (status = published only) — nothing to re-check here.
 * Presentation responsibilities only: validate query params (bounded
 * pagination via PageRequest), call ONE query service, render a ViewModel
 * (PRD §27.1/27.3/27.6). No SQL, no state transitions in views.
 *
 * @covers CAT-003 CAT-005 CAT-007
 */
final class PublicCatalogController extends Controller
{
    /** Sort allowlist for the public listing (deterministic, PRD §27.2). */
    private const SORTS = ['newest', 'name'];

    public function index(): string
    {
        $pageRequest = $this->pageRequest();

        $filters = [
            'categorySlug' => trim((string) $this->request->getGet('category')),
            'tagSlug'      => trim((string) $this->request->getGet('tag')),
            'q'            => trim((string) $this->request->getGet('q')),
        ];

        $filters = array_filter($filters, static fn (string $value): bool => $value !== '');

        $page = service('publicCatalogQuery')->listPublished($filters, $pageRequest);

        $products = array_map(
            static fn ($card): array => $card->toArray(),
            $page->items,
        );

        $categories = service('taxonomyQuery')->listActiveCategories();

        return view('storefront/catalog/index', $this->viewModel([
            'products'   => $products,
            'filters'    => $filters,
            'categories' => $categories,
            'pagination' => [
                'page'        => $page->page,
                'perPage'     => $page->perPage,
                'total'       => $page->total,
                'totalPages' => $page->totalPages(),
                'hasPrevious' => $page->hasPrevious(),
                'hasNext'     => $page->hasNext(),
            ],
        ]));
    }

    /**
     * @return ResponseInterface|string
     */
    public function show(string $slug): ResponseInterface | string
    {
        $detail = service('publicCatalogQuery')->findPublishedBySlug($slug);

        if ($detail === null) {
            return $this->response
                ->setStatusCode(404)
                ->setBody(view('storefront/pages/404', ['title' => 'Product not found']));
        }

        $payload = $detail->toArray();

        return view('storefront/catalog/detail', $this->viewModel([
            'product' => $payload,
        ]) + [
            'title'           => (string) ($payload['product']['display_name'] ?? ''),
            'metaDescription' => $payload['product']['short_description'] ?? null,
        ]);
    }

    /**
     * Active categories only (CAT-003 acceptance: filters show only
     * valid/active values).
     */
    public function categories(): string
    {
        $categories = service('taxonomyQuery')->listActiveCategories();

        return view('storefront/catalog/index', $this->viewModel([
            'products'   => [],
            'filters'    => [],
            'categories' => $categories,
            'pagination' => null,
            'categoriesOnly' => true,
        ]));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function viewModel(array $data): array
    {
        return [
            'title'        => 'Browse fonts',
            'categoriesOnly' => false,
        ] + $data;
    }

    private function pageRequest(): PageRequest
    {
        try {
            return PageRequest::fromQuery((array) $this->request->getGet(), self::SORTS, 'newest');
        } catch (\InvalidArgumentException) {
            // Unknown sort falls back to the default rather than a 500.
            return PageRequest::fromQuery([], self::SORTS, 'newest');
        }
    }
}
