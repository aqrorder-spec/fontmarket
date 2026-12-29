<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Catalog\Domain\Exceptions\CollectionNotFound;
use Modules\Catalog\Domain\Exceptions\InvalidCollection;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Admin collection curation (CAT-009: platform-curated public collections
 * gated by CATALOG_COLLECTIONS_MANAGE per docs/permission-matrix.md —
 * moderator/admin):
 *
 *   GET  /admin/catalog/collections                       listing (all)
 *   POST /admin/catalog/collections                       create
 *   POST /admin/catalog/collections/{id}                 update
 *   POST /admin/catalog/collections/{id}/delete          delete
 *   POST /admin/catalog/collections/{id}/products        attach product
 *   POST /admin/catalog/collections/{id}/products/{pid}/remove  detach
 *
 * Attach accepts any product status (pre-curation); the public read side
 * filters published-only — the CAT-009 acceptance is enforced there.
 *
 * @covers CAT-009
 */
final class AdminCollectionsController extends Controller
{
    /**
     * @return ResponseInterface|string
     */
    public function index(): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $canManage = service('authorizer')->can(Permissions::CATALOG_COLLECTIONS_MANAGE);

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-04c): the list fetches only when
        // the actor may manage it.
        $collections = $canManage ? service('collectionsQuery')->listVisible() : [];

        return view('admin/catalog/collections', [
            'title'            => 'Collections',
            'permissionDenied' => ! $canManage,
            'canManage'        => $canManage,
            'collections'      => $collections,
            'errors'           => session()->getFlashdata('errors') ?? [],
            'success'          => session()->getFlashdata('success') ?? null,
        ]);
    }

    public function store(): ResponseInterface
    {
        if (! $this->validate($this->rules())) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('createCollection')->handle(
                service('actorContext') ?? $this->guestActor(),
                (string) $this->request->getPost('title'),
                (string) $this->request->getPost('slug'),
                $this->nullablePost('description'),
                $this->request->getPost('is_visible') !== '0',
            );
        } catch (InvalidCollection $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        }

        service('session')->setFlashdata('success', 'Collection created.');

        return redirect()->to('admin/catalog/collections');
    }

    public function update(int $id): ResponseInterface
    {
        if (! $this->validate($this->rules())) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('updateCollection')->handle(
                service('actorContext') ?? $this->guestActor(),
                $id,
                (string) $this->request->getPost('title'),
                $this->nullablePost('description'),
                $this->request->getPost('is_visible') !== '0',
            );
        } catch (CollectionNotFound $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        }

        service('session')->setFlashdata('success', sprintf('Collection #%d updated.', $id));

        return redirect()->to('admin/catalog/collections');
    }

    public function delete(int $id): ResponseInterface
    {
        try {
            service('deleteCollection')->handle(
                service('actorContext') ?? $this->guestActor(),
                $id,
            );
        } catch (CollectionNotFound $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        }

        service('session')->setFlashdata('success', sprintf('Collection #%d deleted.', $id));

        return redirect()->to('admin/catalog/collections');
    }

    public function attach(int $id): ResponseInterface
    {
        if (! $this->validate(['product_id' => ['label' => 'Product', 'rules' => 'required|is_natural_no_zero']])) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('attachProductToCollection')->handle(
                service('actorContext') ?? $this->guestActor(),
                $id,
                (int) $this->request->getPost('product_id'),
            );
        } catch (CollectionNotFound | ProductNotFound | InvalidCollection $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        }

        service('session')->setFlashdata('success', sprintf('Product attached to collection #%d.', $id));

        return redirect()->to('admin/catalog/collections');
    }

    public function detach(int $id, int $productId): ResponseInterface
    {
        try {
            service('detachProductFromCollection')->handle(
                service('actorContext') ?? $this->guestActor(),
                $id,
                $productId,
            );
        } catch (CollectionNotFound | InvalidCollection $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/catalog/collections')
                ->with('errors', [$exception->getMessage()]);
        }

        service('session')->setFlashdata('success', sprintf('Product detached from collection #%d.', $id));

        return redirect()->to('admin/catalog/collections');
    }

    /**
     * @return array<string, array{label: string, rules: string}>
     */
    private function rules(): array
    {
        return [
            'title' => ['label' => 'Title', 'rules' => 'required|max_length[191]'],
            'slug'  => ['label' => 'Slug', 'rules' => 'required|max_length[191]|alpha_dash'],
        ];
    }

    private function nullablePost(string $field): ?string
    {
        $value = trim((string) $this->request->getPost($field));

        return $value === '' ? null : $value;
    }

    /** Fallback guest context when the session filter failed to resolve one. */
    private function guestActor(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(null, 'guest', [], [], 'req_guest');
    }
}
