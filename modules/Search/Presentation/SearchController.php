<?php

declare(strict_types=1);

namespace Modules\Search\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Http\ErrorResponse;
use Modules\Search\Application\DTO\ProductSearchResult;
use Modules\Search\Application\DTO\SearchSuggestion;
use Modules\Search\Config\Services as SearchServices;
use Modules\Search\Domain\Exceptions\InvalidSearchFilter;
use Modules\Search\Domain\Exceptions\InvalidSearchTerm;
use Modules\Search\Domain\ValueObjects\SearchCriteria;
use Modules\Search\Domain\ValueObjects\SearchFilters;
use Throwable;

/**
 * Public storefront search surface (SRC-001/002/003): GET /search and
 * GET /search/suggest.
 *
 * Presentation responsibilities only (PRD §27.1/§27.6): validate input
 * with the framework validation, call exactly ONE application service
 * (SearchQuery), then render ViewModel arrays. No SQL, no filter-to-SQL
 * translation, no permission math — those live in the application/domain
 * layers. Public route: no session filter; the use case enforces the
 * CATALOG_PUBLIC_READ permission semantics (guests included).
 *
 * Error posture (PRD §11.3): the HTML surface renders error states in-page;
 * the JSON suggest endpoint uses the shared ErrorResponse envelope.
 *
 * @covers SRC-001 SRC-002 SRC-003
 */
final class SearchController extends Controller
{
    // ----------------------------------------------------------------
    // GET /search — results page (search form + filters + results grid)
    // ----------------------------------------------------------------

    public function index(): ResponseInterface|string
    {
        $searchError        = null;
        $validationErrors   = [];
        $criteria           = SearchCriteria::default();

        if (! $this->validate($this->searchRules())) {
            $searchError      = 'Please check your search parameters and try again.';
            $validationErrors = $this->validator->getErrors();

            return view('storefront/search/results', $this->viewModel($criteria, [], $searchError, $validationErrors, $this->emptyPagination()));
        }

        try {
            $criteria = SearchCriteria::fromQuery($this->request->getGet());
        } catch (InvalidSearchTerm | InvalidSearchFilter $exception) {
            // Domain input floor tripped: render the error state without
            // executing the query (no half-applied criteria).
            return view('storefront/search/results', $this->viewModel(
                $criteria,
                [],
                $exception->getMessage(),
                $validationErrors,
                $this->emptyPagination(),
            ));
        } catch (\InvalidArgumentException) {
            // Unknown sort falls back to the default criteria rather than a
            // 500 (License-module AdminTemplatesController pattern).
            $criteria = SearchCriteria::default();
        }

        try {
            $page = SearchServices::searchQuery()->search($criteria);

            $results = array_map(
                static fn (ProductSearchResult $result): array => $result->toArray(),
                $page->items,
            );

            return view('storefront/search/results', $this->viewModel(
                $criteria,
                $results,
                null,
                [],
                $this->pagination($page, $criteria),
                $page->total,
            ));
        } catch (Throwable $failure) {
            // Adapter/infrastructure failure: log internally, render the
            // generic error state — never leak SQL/stack to the client
            // (PRD §11.3).
            log_message(
                'error',
                '[search] search query failed: {msg}',
                ['msg' => $failure->getMessage()],
            );

            // PM3-SRC-02 (PM-AUD-03): an infrastructure failure is a 5xx —
            // rendered as 200 it was invisible to clients, caches and
            // status-code monitoring alike (PM3-SRC-01 shipped behind it).
            return service('response')->setStatusCode(503)->setBody(view('storefront/search/results', $this->viewModel(
                $criteria,
                [],
                'Search is temporarily unavailable. Please try again shortly.',
                [],
                $this->emptyPagination(),
            )));
        }
    }

    // ----------------------------------------------------------------
    // GET /search/suggest — typeahead JSON (published products only)
    // ----------------------------------------------------------------

    public function suggest(): ResponseInterface
    {
        $rules = [
            'q' => ['label' => 'Search term', 'rules' => 'required|max_length[120]'],
            'limit' => ['label' => 'Limit', 'rules' => 'permit_empty|is_natural'],
        ];

        if (! $this->validate($rules)) {
            return ErrorResponse::json(
                $this->response,
                'SEARCH_TERM_INVALID',
                'The search term is invalid.',
                422,
                $this->fieldErrors($this->validator->getErrors()),
            );
        }

        $limit = (int) ($this->request->getGet('limit') ?: 5);

        try {
            $suggestions = SearchServices::searchQuery()->suggest(
                (string) $this->request->getGet('q'),
                $limit,
            );
        } catch (InvalidSearchTerm) {
            return ErrorResponse::json(
                $this->response,
                'SEARCH_TERM_INVALID',
                'The search term is invalid.',
                422,
            );
        } catch (Throwable $failure) {
            // PM-RIDER-03 (PM3-SRC-02 closure completion): the JSON arm of
            // the failure-mask family — a DB failure was a framework 500
            // here while the index surface had already been remediated.
            // Log internally, answer a generic 503, never leak SQL.
            log_message('error', '[search] suggest failed: {msg}', ['msg' => $failure->getMessage()]);

            return ErrorResponse::json(
                $this->response,
                'SEARCH_UNAVAILABLE',
                'Search suggestions are temporarily unavailable. Please try again shortly.',
                503,
            );
        }

        return $this->response->setJSON([
            'suggestions' => array_map(
                static fn (SearchSuggestion $suggestion): array => $suggestion->toArray(),
                $suggestions,
            ),
        ]);
    }

    // ----------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // ----------------------------------------------------------------

    /**
     * Validation rules; allowlist members are sourced from the domain
     * constants so controller validation and domain floor can never drift.
     *
     * @return array<string, array{label: string, rules: string}>
     */
    private function searchRules(): array
    {
        return [
            'q' => [
                'label' => 'Search',
                'rules' => 'permit_empty|max_length[191]',
            ],
            'classification' => [
                'label' => 'Classification',
                'rules' => 'permit_empty|in_list[' . implode(',', SearchFilters::ALLOWED_CLASSIFICATIONS) . ']',
            ],
            'category' => ['label' => 'Category', 'rules' => 'permit_empty|max_length[191]'],
            'tag' => ['label' => 'Tag', 'rules' => 'permit_empty|max_length[191]'],
            'style' => ['label' => 'Style', 'rules' => 'permit_empty|max_length[191]'],
            'price_min' => ['label' => 'Min price', 'rules' => 'permit_empty|is_natural'],
            'price_max' => ['label' => 'Max price', 'rules' => 'permit_empty|is_natural'],
            'page' => ['label' => 'Page', 'rules' => 'permit_empty|is_natural'],
            'perPage' => ['label' => 'Per page', 'rules' => 'permit_empty|is_natural'],
            // 'sort' deliberately NOT validated here: an unknown sort falls
            // back to the default criteria (the \InvalidArgumentException
            // catch below) rather than rendering an error state — verified
            // by testUnknownSortFallsBackToDefaultWithoutError.
        ];
    }

    /**
     * @param list<array<string, mixed>> $results
     * @param array<string, int|bool> $pagination
     *
     * @return array<string, mixed>
     */
    private function viewModel(
        SearchCriteria $criteria,
        array $results,
        ?string $searchError,
        array $validationErrors,
        array $pagination,
        int $resultCount = 0,
    ): array {
        $filters = $criteria->filters();

        return [
            'title'                => 'Search fonts',
            'metaDescription'      => 'Search the FontMarket catalog by name, foundry, tag, or description.',
            'queryTerm'            => $criteria->term()?->value() ?? '',
            'hasUserConstraints'   => $criteria->hasUserConstraints(),
            'results'              => $results,
            'resultCount'          => $resultCount,
            'searchError'          => $searchError,
            'validationErrors'     => $validationErrors,
            'filters'              => [
                'classification' => $filters->classification ?? '',
                'category'       => $filters->categorySlug ?? '',
                'tag'            => $filters->tagSlug ?? '',
                'style'          => $filters->styleDescriptor ?? '',
                'price_min'      => $filters->priceMinMinor !== null ? (string) $filters->priceMinMinor : '',
                'price_max'      => $filters->priceMaxMinor !== null ? (string) $filters->priceMaxMinor : '',
            ],
            'classificationOptions' => SearchFilters::ALLOWED_CLASSIFICATIONS,
            'sortOptions'           => SearchCriteria::SORTS,
            'activeSort'            => $criteria->page()->sort,
            'perPage'               => $criteria->page()->perPage,
            'pagination'            => $pagination,
        ];
    }

    /**
     * Pagination block with pre-built URLs (views never assemble query
     * strings; RBAC-REQ-02 spirit — no logic in views).
     *
     * @param \Common\Pagination\PageResult<ProductSearchResult> $page
     *
     * @return array<string, int|bool|string|null>
     */
    private function pagination(\Common\Pagination\PageResult $page, SearchCriteria $criteria): array
    {
        return [
            'page'        => $page->page,
            'perPage'     => $page->perPage,
            'total'       => $page->total,
            'totalPages'  => $page->totalPages(),
            'hasPrevious' => $page->hasPrevious(),
            'hasNext'     => $page->hasNext(),
            'prevUrl'     => $page->hasPrevious() ? $this->pageUrl($criteria, $page->page - 1) : null,
            'nextUrl'     => $page->hasNext() ? $this->pageUrl($criteria, $page->page + 1) : null,
        ];
    }

    /**
     * @return array<string, int|bool>
     */
    private function emptyPagination(): array
    {
        return [
            'page'        => 1,
            'perPage'     => 0,
            'total'       => 0,
            'totalPages'  => 1,
            'hasPrevious' => false,
            'hasNext'     => false,
        ];
    }

    /**
     * Page URL preserving the current term/filters/sort/perPage.
     */
    private function pageUrl(SearchCriteria $criteria, int $page): string
    {
        $filters = $criteria->filters();
        $params = [];

        if ($criteria->term() !== null) {
            $params['q'] = $criteria->term()->value();
        }

        foreach ([
            'classification' => $filters->classification,
            'category'       => $filters->categorySlug,
            'tag'            => $filters->tagSlug,
            'style'          => $filters->styleDescriptor,
        ] as $key => $value) {
            if ($value !== null) {
                $params[$key] = $value;
            }
        }

        if ($filters->priceMinMinor !== null) {
            $params['price_min'] = $filters->priceMinMinor;
        }

        if ($filters->priceMaxMinor !== null) {
            $params['price_max'] = $filters->priceMaxMinor;
        }

        $params['sort']    = $criteria->page()->sort;
        $params['perPage'] = $criteria->page()->perPage;
        $params['page']    = $page;

        return '/search?' . http_build_query($params);
    }

    /**
     * @param array<string, string> $errors
     *
     * @return list<array<string, string>>
     */
    private function fieldErrors(array $errors): array
    {
        $fieldErrors = [];

        foreach ($errors as $field => $message) {
            $fieldErrors[] = ['field' => (string) $field, 'message' => (string) $message];
        }

        return $fieldErrors;
    }
}
