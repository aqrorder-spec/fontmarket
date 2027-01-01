<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Pagination\PageRequest;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\InvalidTaxonomyValue;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Modules\Catalog\Domain\Exceptions\ProductSlugTaken;

/**
 * Creator product CRUD + lifecycle actions (CAT-001/007):
 *
 *   GET  /creator/products              own listing (every status)
 *   GET  /creator/products/new         create form
 *   POST /creator/products              create draft
 *   GET  /creator/products/{id}/edit    edit form (aggregate detail)
 *   POST /creator/products/{id}/update  update details (draft/rework only)
 *   POST /creator/products/{id}/taxonomy assign categories/tags
 *   POST /creator/products/{id}/submit  submit for review
 *   POST /creator/products/{id}/publish publish (approved)
 *   POST /creator/products/{id}/archive  archive (published)
 *
 * Session filter guards the route group; the authoritative
 * CATALOG_PRODUCTS_MANAGE + ownership checks fire inside each use case
 * (IDOR: creator A never touches creator B's product). One application
 * service per action; ViewModel arrays only.
 *
 * @covers CAT-001 CAT-007
 */
final class CreatorProductsController extends Controller
{
    private const SORTS = ['updated', 'id'];

    /**
     * @return ResponseInterface|string
     */
    public function index(): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        $page = service('creatorProductsQuery')->listForCreator(
            (int) $actor->userId,
            $this->pageRequest(),
        );

        $products = array_map(
            static fn ($row): array => $row->toArray(),
            $page->items,
        );

        return view('creator/products/index', [
            'title'     => 'Your products',
            'products'  => $products,
            'pagination' => [
                'page'        => $page->page,
                'perPage'     => $page->perPage,
                'total'       => $page->total,
                'totalPages'  => $page->totalPages(),
                'hasPrevious' => $page->hasPrevious(),
                'hasNext'     => $page->hasNext(),
            ],
            'errors'    => session()->getFlashdata('errors') ?? [],
            'success'   => session()->getFlashdata('success') ?? null,
        ]);
    }

    /**
     * @return ResponseInterface|string
     */
    public function create(): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        return view('creator/products/form', $this->formViewModel(
            $this->formValues(null),
            [],
            '/creator/products',
            null,
        ));
    }

    public function store(): ResponseInterface
    {
        if (! $this->validate($this->rules())) {
            return redirect()->to('creator/products/new')
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('createProduct')->handle(
                service('actorContext') ?? $this->guestActor(),
                $this->productInput(),
            );
        } catch (ProductSlugTaken $exception) {
            return redirect()->to('creator/products/new')
                ->withInput()
                ->with('errors', ['slug' => $exception->getMessage()]);
        } catch (AuthorizationDeniedException) {
            return redirect()->to('creator/products')
                ->with('errors', ['permission' => 'You are not allowed to manage products.']);
        }

        $this->flashNotice('Draft product created.');

        return redirect()->to('creator/products');
    }

    /**
     * @return ResponseInterface|string
     */
    public function edit(int $productId): ResponseInterface | string
    {
        $actor = service('actorContext');

        if ($actor === null || $actor->isGuest()) {
            return redirect()->to('/login');
        }

        // IDOR-safe read: foreign/unknown products resolve to null (404).
        $detail = service('creatorProductsQuery')->productForEdit($productId, (int) $actor->userId);

        if ($detail === null) {
            $this->flashError('Product not found.');

            return redirect()->to('creator/products');
        }

        // The edit query hands over the ProductDetail DTO; the form helpers
        // take its ViewModel-safe array form (F-15: this used to fatal).
        $detail = $detail->toArray();

        return view('creator/products/form', $this->formViewModel(
            $this->formValues($detail),
            [],
            '/creator/products/' . $productId . '/update',
            $productId,
            $detail,
        ));
    }

    public function update(int $productId): ResponseInterface
    {
        if (! $this->validate($this->rules())) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->withInput()
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('updateProduct')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                $this->productInput(),
            );
        } catch (AuthorizationDeniedException) {
            return redirect()->to('creator/products')
                ->with('errors', ['permission' => 'You can only edit your own products.']);
        } catch (ProductNotFound $exception) {
            return redirect()->to('creator/products')
                ->with('errors', ['product' => $exception->getMessage()]);
        } catch (ProductNotEditable $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['status' => $exception->getMessage()]);
        }

        $this->flashNotice('Product saved.');

        return redirect()->to('creator/products/' . $productId . '/edit');
    }

    /**
     * @param int $productId
     */
    public function taxonomy(int $productId): ResponseInterface
    {
        $rules = [
            'categories' => ['permit_empty'],
            'tags'       => ['permit_empty'],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('assignProductTaxonomy')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                $this->idList((array) $this->request->getPost('categories')),
                $this->idList((array) $this->request->getPost('tags')),
            );
        } catch (AuthorizationDeniedException) {
            return redirect()->to('creator/products')
                ->with('errors', ['permission' => 'You can only edit your own products.']);
        } catch (ProductNotFound $exception) {
            return redirect()->to('creator/products')
                ->with('errors', ['product' => $exception->getMessage()]);
        } catch (InvalidTaxonomyValue $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['taxonomy' => $exception->getMessage()]);
        }

        $this->flashNotice('Categories and tags updated.');

        return redirect()->to('creator/products/' . $productId . '/edit');
    }

    public function submit(int $productId): ResponseInterface
    {
        try {
            service('submitProductForReview')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                (string) $this->request->getPost('note'),
            );
        } catch (AuthorizationDeniedException) {
            return redirect()->to('creator/products')
                ->with('errors', ['permission' => 'You can only submit your own products.']);
        } catch (ProductNotFound $exception) {
            return redirect()->to('creator/products')
                ->with('errors', ['product' => $exception->getMessage()]);
        } catch (InvalidProductState $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['status' => $exception->getMessage()]);
        }

        $this->flashNotice('Product submitted for review.');

        return redirect()->to('creator/products');
    }

    public function publish(int $productId): ResponseInterface
    {
        try {
            service('publishProduct')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
            );
        } catch (AuthorizationDeniedException) {
            return redirect()->to('creator/products')
                ->with('errors', ['permission' => 'You can only publish your own products.']);
        } catch (ProductNotFound $exception) {
            return redirect()->to('creator/products')
                ->with('errors', ['product' => $exception->getMessage()]);
        } catch (InvalidProductState $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['status' => $exception->getMessage()]);
        }

        $this->flashNotice('Product published.');

        return redirect()->to('creator/products');
    }

    public function archive(int $productId): ResponseInterface
    {
        try {
            service('archiveProduct')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                (string) $this->request->getPost('note'),
            );
        } catch (AuthorizationDeniedException) {
            return redirect()->to('creator/products')
                ->with('errors', ['permission' => 'You can only archive your own products.']);
        } catch (ProductNotFound $exception) {
            return redirect()->to('creator/products')
                ->with('errors', ['product' => $exception->getMessage()]);
        } catch (InvalidProductState $exception) {
            return redirect()->to('creator/products')
                ->with('errors', ['status' => $exception->getMessage()]);
        }

        $this->flashNotice('Product archived.');

        return redirect()->to('creator/products');
    }

    // --------------------------------------------------------------------
    // ViewModel helpers (PRD §27.6: explicit view data contracts)
    // --------------------------------------------------------------------

    /**
     * @return array<string, array{label: string, rules: string}>
     */
    private function rules(): array
    {
        return [
            'slug'            => ['label' => 'Slug', 'rules' => 'required|max_length[191]|alpha_dash'],
            'display_name'    => ['label' => 'Display name', 'rules' => 'required|max_length[191]'],
            'family_name'     => ['label' => 'Family name', 'rules' => 'required|max_length[191]'],
            'foundry'         => ['label' => 'Foundry', 'rules' => 'permit_empty|max_length[191]'],
            'short_description' => ['label' => 'Short description', 'rules' => 'permit_empty|max_length[255]'],
            // PM-RIDER-03 (PM3-CAT-04): the TEXT storage floor — 65535
            // bytes ÷ utf8mb4's worst-case 4 bytes per char = 16383 chars,
            // byte-safe by construction (a body over the TEXT budget was a
            // raw 'Data too long' at the engine, under strict mode).
            'full_description'  => ['label' => 'Full description', 'rules' => 'permit_empty|max_length[16383]'],
            'design_story'    => ['label' => 'Design story', 'rules' => 'permit_empty|max_length[16383]'],
            'usage_notes'     => ['label' => 'Usage notes', 'rules' => 'permit_empty|max_length[16383]'],
        ];
    }

    /**
     * @param array<string, mixed>|null $detail
     *
     * @return array<string, string>
     */
    private function formValues(?array $detail): array
    {
        $values = [
            'slug'               => '',
            'display_name'       => '',
            'family_name'        => '',
            'foundry'            => '',
            'short_description'  => '',
            'full_description'   => '',
            'design_story'       => '',
            'usage_notes'        => '',
        ];

        if ($detail !== null) {
            $product = (array) ($detail['product'] ?? []);

            $values['slug']              = (string) ($product['slug'] ?? '');
            $values['display_name']      = (string) ($product['display_name'] ?? '');
            $values['family_name']       = (string) ($detail['family_name'] ?? '');
            $values['foundry']            = (string) ($detail['foundry'] ?? '');
            $values['short_description'] = (string) ($product['short_description'] ?? '');
            $values['full_description']  = (string) ($product['full_description'] ?? '');
            $values['design_story']      = (string) ($product['design_story'] ?? '');
            $values['usage_notes']       = (string) ($product['usage_notes'] ?? '');
        }

        // POST values win (validation failure keeps old input).
        $post = $this->request->getPost();
        $post = is_array($post) ? $post : [];

        foreach (array_keys($values) as $key) {
            if (array_key_exists($key, $post)) {
                $values[$key] = (string) $post[$key];
            }
        }

        return $values;
    }

    /**
     * Edit surface carries the full aggregate detail (styles, metadata,
     * taxonomy, options panels are rendered from this ViewModel).
     *
     * @param array<string, string>          $form
     * @param array<string, string>          $errors
     * @param array<string, mixed>|null      $detail
     *
     * @return array<string, mixed>
     */
    private function formViewModel(array $form, array $errors, string $action, ?int $productId, ?array $detail = null): array
    {
        $categories       = service('taxonomyQuery')->listActiveCategories();
        $tags              = service('taxonomyQuery')->listActiveTags();
        $licenseTemplates  = \Modules\License\Config\Services::licenseOptionQuery()->listActive();
        $licenseTemplates  = array_map(
            static fn ($template): array => $template->toArray(),
            $licenseTemplates,
        );

        return [
            'title'              => $productId === null ? 'New product' : 'Edit product',
            'form'               => $form,
            'errors'             => $errors,
            'flashErrors'       => session()->getFlashdata('errors') ?? [],
            'action'             => $action,
            'productId'          => $productId,
            'detail'             => $detail,
            'product'            => $detail['product'] ?? null,
            'familyName'         => $detail['family_name'] ?? '',
            'foundry'            => $detail['foundry'] ?? null,
            'styles'             => $detail['styles'] ?? [],
            'metadata'           => $detail['metadata'] ?? null,
            'assignedCategories' => $detail['categories'] ?? [],
            'assignedTags'      => $detail['tags'] ?? [],
            'licenseOptions'     => $detail['license_options'] ?? [],
            'activeCategories'   => $categories,
            'activeTags'         => $tags,
            'licenseTemplates'   => $licenseTemplates,
            'submitLabel'        => $productId === null ? 'Create draft' : 'Save details',
            'success'            => session()->getFlashdata('success') ?? null,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function productInput(): array
    {
        $post = $this->request->getPost();
        $post = is_array($post) ? $post : [];

        return [
            'slug'              => (string) ($post['slug'] ?? ''),
            'displayName'       => (string) ($post['display_name'] ?? ''),
            'familyName'        => (string) ($post['family_name'] ?? ''),
            'foundry'           => $this->nullablePost('foundry'),
            'shortDescription'  => $this->nullablePost('short_description'),
            'fullDescription'   => $this->nullablePost('full_description'),
            'designStory'       => $this->nullablePost('design_story'),
            'usageNotes'        => $this->nullablePost('usage_notes'),
        ];
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return list<int>
     */
    private function idList(array $raw): array
    {
        $ids = [];

        foreach ($raw as $value) {
            if (is_numeric($value)) {
                $ids[] = (int) $value;
            }
        }

        return array_values(array_unique($ids));
    }

    private function nullablePost(string $field): ?string
    {
        $value = $this->request->getPost($field);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function pageRequest(): PageRequest
    {
        try {
            return PageRequest::fromQuery((array) $this->request->getGet(), self::SORTS, 'updated');
        } catch (\InvalidArgumentException) {
            return PageRequest::fromQuery([], self::SORTS, 'updated');
        }
    }

    /** Fallback guest context when the session filter failed to resolve one. */
    private function guestActor(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(null, 'guest', [], [], 'req_guest');
    }

    private function flashNotice(string $message): void
    {
        service('session')->setFlashdata('creatorProductsNotice', $message);
    }

    private function flashError(string $message): void
    {
        service('session')->setFlashdata('creatorProductsError', $message);
    }
}
