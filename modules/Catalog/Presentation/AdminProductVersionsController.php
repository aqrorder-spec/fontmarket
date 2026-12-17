<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;

/**
 * Admin product version history view (CAT-008: snapshot perubahan penting
 * dapat ditelusuri — important changes are traceable):
 *
 *   GET /admin/catalog/products/{id}/versions
 *
 * Read-only surface: the queue lists the immutable product_versions rows
 * (version, status, change summary, reason, actor, timestamp) newest
 * first. Read gate: MODERATION_PRODUCTS_DECIDE or MODERATION_PRODUCTS_
 * SUSPEND (the moderation surface reads history to decide/review); the
 * controller checks the snapshot once before rendering.
 *
 * @covers CAT-008
 */
final class AdminProductVersionsController extends Controller
{
    /**
     * @return ResponseInterface|string
     */
    public function index(int $productId): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $canDecide  = service('authorizer')->can(Permissions::MODERATION_PRODUCTS_DECIDE);
        $canSuspend = service('authorizer')->can(Permissions::MODERATION_PRODUCTS_SUSPEND);

        if (! $canDecide && ! $canSuspend) {
            return $this->response
                ->setStatusCode(403)
                ->setBody(view('admin/catalog/versions', [
                    'title'            => 'Product versions',
                    'permissionDenied' => true,
                    'productId'        => $productId,
                    'versions'         => [],
                    'pagination'      => null,
                    'errors'          => [],
                    'success'         => null,
                ]));
        }

        $pageRequest = $this->pageRequest();
        $result      = service('productVersionsQuery')->listForProduct($productId, $pageRequest);

        $rows = array_map(
            static fn ($row): array => $row->toArray(),
            $result->items,
        );

        return view('admin/catalog/versions', [
            'title'            => sprintf('Product #%d versions', $productId),
            'permissionDenied' => false,
            'productId'        => $productId,
            'versions'         => $rows,
            'pagination'        => [
                'page'        => $result->page,
                'perPage'     => $result->perPage,
                'total'       => $result->total,
                'totalPages'  => $result->totalPages(),
                'hasPrevious' => $result->hasPrevious(),
                'hasNext'     => $result->hasNext(),
            ],
            'errors'          => session()->getFlashdata('errors') ?? [],
            'success'         => session()->getFlashdata('success') ?? null,
        ]);
    }

    private function pageRequest(): PageRequest
    {
        try {
            return PageRequest::fromQuery((array) $this->request->getGet(), ['id'], 'id');
        } catch (\InvalidArgumentException) {
            return PageRequest::fromQuery([], ['id'], 'id');
        }
    }
}
