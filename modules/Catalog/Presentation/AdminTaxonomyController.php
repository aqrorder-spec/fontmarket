<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Catalog\Domain\Exceptions\InvalidTaxonomyValue;
use Modules\Catalog\Domain\Exceptions\TaxonomyValueNotFound;

/**
 * Admin taxonomy management (CAT-003: categories/tags CRUD gated by
 * CATALOG_TAXONOMY_MANAGE per docs/permission-matrix.md — moderator/admin):
 *
 *   GET  /admin/catalog/taxonomy                  listing (active + inactive)
 *   POST /admin/catalog/taxonomy/categories       create category
 *   POST /admin/catalog/taxonomy/categories/{id} update category
 *   POST /admin/catalog/taxonomy/tags             create tag
 *   POST /admin/catalog/taxonomy/tags/{id}        update tag
 *
 * Deactivation is an is_active toggle — rows are never deleted, so
 * product mappings keep their targets while the value stops appearing in
 * filters and assignments.
 *
 * @covers CAT-003
 */
final class AdminTaxonomyController extends Controller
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

        $canManage = service('authorizer')->can(Permissions::CATALOG_TAXONOMY_MANAGE);

        // PM5-REM-02 (PM-AUD-05 PM5-ADM-04c): the list fetches only when
        // the actor may manage it — a denied viewer never pays the query
        // (and never sees data the gate refuses).
        $taxonomy = $canManage ? service('taxonomyQuery')->listForAdmin(true) : ['categories' => [], 'tags' => []];

        return view('admin/catalog/taxonomy', [
            'title'            => 'Catalog taxonomy',
            'permissionDenied' => ! $canManage,
            'canManage'        => $canManage,
            'categories'       => $taxonomy['categories'],
            'tags'             => $taxonomy['tags'],
            'errors'           => session()->getFlashdata('errors') ?? [],
            'success'          => session()->getFlashdata('success') ?? null,
        ]);
    }

    public function storeCategory(): ResponseInterface
    {
        return $this->store(TaxonomyType::CATEGORY);
    }

    public function updateCategory(int $id): ResponseInterface
    {
        return $this->update(TaxonomyType::CATEGORY, $id);
    }

    public function storeTag(): ResponseInterface
    {
        return $this->store(TaxonomyType::TAG);
    }

    public function updateTag(int $id): ResponseInterface
    {
        return $this->update(TaxonomyType::TAG, $id);
    }

    // --------------------------------------------------------------------
    // Shared paths (one application service call per action)
    // --------------------------------------------------------------------

    private function store(TaxonomyType $type): ResponseInterface
    {
        if (! $this->validate($this->rules())) {
            return redirect()->to('admin/catalog/taxonomy')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('createTaxonomyValue')->handle(
                service('actorContext') ?? $this->guestActor(),
                $type,
                (string) $this->request->getPost('name'),
                (string) $this->request->getPost('slug'),
                $this->request->getPost('is_active') !== '0',
            );
        } catch (InvalidTaxonomyValue $exception) {
            return redirect()->to('admin/catalog/taxonomy')
                ->with('errors', [$type->label() => $exception->getMessage()]);
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/catalog/taxonomy')
                ->with('errors', [$exception->getMessage()]);
        }

        service('session')->setFlashdata('taxonomyNotice', sprintf('%s created.', ucfirst($type->label())));

        return redirect()->to('admin/catalog/taxonomy');
    }

    private function update(TaxonomyType $type, int $id): ResponseInterface
    {
        // PM-RIDER-03 (PM3-CAT-04): the update path validates the NAME only —
        // slug is immutable on update (the update command's own signature
        // takes name + is_active; the old shared rule set validated a slug
        // that was never passed, a dead rule promising a rename the flow
        // never performed).
        if (! $this->validate($this->updateRules())) {
            return redirect()->to('admin/catalog/taxonomy')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('updateTaxonomyValue')->handle(
                service('actorContext') ?? $this->guestActor(),
                $type,
                $id,
                (string) $this->request->getPost('name'),
                $this->request->getPost('is_active') !== '0',
            );
        } catch (TaxonomyValueNotFound $exception) {
            return redirect()->to('admin/catalog/taxonomy')
                ->with('errors', [$exception->getMessage()]);
        } catch (AuthorizationDeniedException $exception) {
            return redirect()->to('admin/catalog/taxonomy')
                ->with('errors', [$exception->getMessage()]);
        }

        service('session')->setFlashdata('taxonomyNotice', sprintf('%s #%d updated.', ucfirst($type->label()), $id));

        return redirect()->to('admin/catalog/taxonomy');
    }

    /**
     * @return array<string, array{label: string, rules: string}>
     */
    private function rules(): array
    {
        return [
            'name' => ['label' => 'Name', 'rules' => 'required|max_length[191]'],
            'slug' => ['label' => 'Slug', 'rules' => 'required|max_length[191]|alpha_dash'],
        ];
    }

    /**
     * PM-RIDER-03 (PM3-CAT-04): the update path's rule set — name only
     * (slug is immutable: the command never takes it; the create flow's
     * rules() above is unchanged).
     *
     * @return array<string, array{label: string, rules: string}>
     */
    private function updateRules(): array
    {
        return [
            'name' => ['label' => 'Name', 'rules' => 'required|max_length[191]'],
        ];
    }

    /** Fallback guest context when the session filter failed to resolve one. */
    private function guestActor(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(null, 'guest', [], [], 'req_guest');
    }
}
