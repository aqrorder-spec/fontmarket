<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Pagination\PageRequest;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Admin/moderator product moderation surface (CAT-007; PRD §11.2 /admin
 * group):
 *
 *   GET  /admin/moderation/products            decision queue
 *   POST /admin/moderation/products/{id}/approve | reject | request-changes
 *   POST /admin/moderation/products/{id}/suspend | resolve
 *
 * The AUTHORITATIVE permission checks live in the use cases
 * (MODERATION_PRODUCTS_DECIDE for decisions, MODERATION_PRODUCTS_SUSPEND
 * for suspend/resolve — RBAC-REQ-03); the read path below applies the same
 * snapshot check once before rendering (no per-row permission lookups,
 * PRD §27.5 rules 3-4). Every decision is audited with actor, target,
 * action, outcome, timestamp (invariant 13).
 *
 * @covers CAT-007
 */
final class AdminModerationController extends Controller
{
    /**
     * Presentation-only status labels (no permission logic in views).
     */
    private const STATUS_LABELS = [
        'draft'             => 'Draft',
        'submitted'         => 'Submitted',
        'under_review'      => 'Under review',
        'changes_requested' => 'Changes requested',
        'approved'          => 'Approved',
        'published'         => 'Published',
        'suspended'         => 'Suspended',
        'rejected'          => 'Rejected',
        'archived'          => 'Archived',
    ];

    /**
     * @return ResponseInterface|string
     */
    public function index(): ResponseInterface | string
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
                ->setBody(view('admin/catalog/moderation', [
                    'title'            => 'Product moderation',
                    'permissionDenied' => true,
                    'products'        => [],
                    'pagination'      => null,
                    'canDecide'       => false,
                    'canSuspend'      => false,
                    'errors'          => [],
                    'success'         => null,
                ]));
        }

        $pageRequest = $this->pageRequest();
        $result      = service('moderationQueueQuery')->listQueue($pageRequest);

        $rows = array_map(
            function ($row): array {
                $payload = $row->toArray();
                $payload['status_label'] = self::STATUS_LABELS[$payload['status']] ?? $payload['status'];

                return $payload;
            },
            $result->items,
        );

        return view('admin/catalog/moderation', [
            'title'            => 'Product moderation',
            'permissionDenied' => false,
            'products'         => $rows,
            'pagination'        => [
                'page'        => $result->page,
                'perPage'     => $result->perPage,
                'total'       => $result->total,
                'totalPages'  => $result->totalPages(),
                'hasPrevious' => $result->hasPrevious(),
                'hasNext'     => $result->hasNext(),
            ],
            'canDecide'        => $canDecide,
            'canSuspend'      => $canSuspend,
            'statusLabels'    => self::STATUS_LABELS,
            'errors'          => session()->getFlashdata('errors') ?? [],
            'success'         => session()->getFlashdata('success') ?? null,
        ]);
    }

    public function pickup(int $productId): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        try {
            $product = service('pickUpProductForReview')->handle(
                $actor,
                $productId,
                (string) $this->request->getPost('note'),
            );

            return redirect()->to('admin/moderation/products')
                ->with('success', sprintf('Product #%d picked up for review.', (int) ($product->id ?? $productId)));
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/moderation/products')
                ->with('errors', [$exception->getMessage()]);
        } catch (\InvalidArgumentException | ProductNotFound | InvalidProductState $exception) {
            return redirect()->to('admin/moderation/products')
                ->with('errors', [$exception->getMessage()]);
        }
    }

    public function approve(int $productId): ResponseInterface
    {
        return $this->decide($productId, ProductStatus::APPROVED, (string) $this->request->getPost('note'));
    }

    public function reject(int $productId): ResponseInterface
    {
        return $this->decide($productId, ProductStatus::REJECTED, (string) $this->request->getPost('reason'));
    }

    public function requestChanges(int $productId): ResponseInterface
    {
        return $this->decide($productId, ProductStatus::CHANGES_REQUESTED, (string) $this->request->getPost('reason'));
    }

    public function suspend(int $productId): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        try {
            $product = service('suspendProduct')->handle(
                $actor,
                $productId,
                (string) $this->request->getPost('reason'),
            );

            return redirect()->to('admin/moderation/products')
                ->with('success', sprintf('Product #%d suspended.', (int) ($product->id ?? $productId)));
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/moderation/products')
                ->with('errors', [$exception->getMessage()]);
        } catch (ProductNotFound | InvalidProductState $exception) {
            return redirect()->to('admin/moderation/products')
                ->with('errors', [$exception->getMessage()]);
        }
    }

    public function resolve(int $productId): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $target = (string) $this->request->getPost('target');
        $to     = in_array($target, ProductStatus::suspensionTargets(), true)
            ? ProductStatus::from($target)
            : ProductStatus::UNDER_REVIEW;

        try {
            $product = service('resolveSuspension')->handle(
                $actor,
                $productId,
                $to,
                (string) $this->request->getPost('reason'),
            );

            return redirect()->to('admin/moderation/products')
                ->with('success', sprintf('Product #%d resolved to "%s".', (int) ($product->id ?? $productId), $product->status->value));
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/moderation/products')
                ->with('errors', [$exception->getMessage()]);
        } catch (\InvalidArgumentException | ProductNotFound | InvalidProductState $exception) {
            return redirect()->to('admin/moderation/products')
                ->with('errors', [$exception->getMessage()]);
        }
    }

    // --------------------------------------------------------------------
    // Shared decision path (approve/reject/request-changes → DecideProduct)
    // --------------------------------------------------------------------

    private function decide(int $productId, ProductStatus $to, string $reason): ResponseInterface
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        try {
            $product = service('decideProduct')->handle($actor, $productId, $to, $reason);

            return redirect()->to('admin/moderation/products')
                ->with('success', sprintf('Product #%d moved to "%s".', (int) ($product->id ?? $productId), $product->status->value));
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/moderation/products')
                ->with('errors', [$exception->getMessage()]);
        } catch (\InvalidArgumentException | ProductNotFound | InvalidProductState $exception) {
            return redirect()->to('admin/moderation/products')
                ->with('errors', [$exception->getMessage()]);
        }
    }

    private function pageRequest(): PageRequest
    {
        try {
            return PageRequest::fromQuery((array) $this->request->getGet(), ['updated', 'id'], 'updated');
        } catch (\InvalidArgumentException) {
            return PageRequest::fromQuery([], ['updated', 'id'], 'updated');
        }
    }
}
