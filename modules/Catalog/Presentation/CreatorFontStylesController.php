<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Modules\Catalog\Domain\Exceptions\FontStyleNotFound;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Creator font style management (CAT-002: styles belong to the family,
 * display order adjustable):
 *
 *   POST /creator/products/{id}/styles/add      add a style (appends)
 *   POST /creator/products/{id}/styles/reorder  rewrite display order
 *   POST /creator/products/{id}/styles/{sid}/remove
 *
 * Session filter guards the group; the authoritative
 * CATALOG_PRODUCTS_MANAGE + ownership checks fire in the use cases.
 * One application service call per action; flash-based feedback only.
 *
 * @covers CAT-002
 */
final class CreatorFontStylesController extends Controller
{
    /**
     * @var array<string, array{label: string, rules: string}>
     */
    protected array $styleRules = [
        'name'   => ['label' => 'Style name', 'rules' => 'required|max_length[191]'],
        'weight' => ['label' => 'Weight', 'rules' => 'permit_empty|max_length[32]'],
        'width'  => ['label' => 'Width', 'rules' => 'permit_empty|max_length[32]'],
        'slant'  => ['label' => 'Slant', 'rules' => 'permit_empty|max_length[32]'],
        'style'  => ['label' => 'Style', 'rules' => 'permit_empty|max_length[64]'],
    ];

    public function add(int $productId): ResponseInterface
    {
        if (! $this->validate($this->styleRules)) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            service('addFontStyle')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                [
                    'name'   => (string) $this->request->getPost('name'),
                    'weight' => $this->nullablePost('weight'),
                    'width'  => $this->nullablePost('width'),
                    'slant'  => $this->nullablePost('slant'),
                    'style'  => $this->nullablePost('style'),
                ],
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

        $this->flashNotice('Style added.');

        return redirect()->to('creator/products/' . $productId . '/edit');
    }

    public function reorder(int $productId): ResponseInterface
    {
        // Accepts a comma-separated id list ("3,1,2") or an array.
        $posted = $this->request->getPost('style_order');

        $styleIds = [];

        if (is_string($posted)) {
            $items = preg_split('/[\s,]+/u', trim($posted)) ?: [];
        } elseif (is_array($posted)) {
            $items = $posted;
        } else {
            $items = [];
        }

        foreach ($items as $value) {
            if (is_numeric($value)) {
                $styleIds[] = (int) $value;
            }
        }

        $styleIds = array_values(array_unique($styleIds));

        if ($styleIds === []) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['order' => 'A non-empty style order is required.']);
        }

        try {
            service('reorderFontStyles')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                $styleIds,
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
        } catch (FontStyleNotFound $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['order' => $exception->getMessage()]);
        }

        $this->flashNotice('Style order saved.');

        return redirect()->to('creator/products/' . $productId . '/edit');
    }

    public function remove(int $productId, int $styleId): ResponseInterface
    {
        try {
            service('removeFontStyle')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                $styleId,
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
        } catch (FontStyleNotFound $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['style' => $exception->getMessage()]);
        }

        $this->flashNotice('Style removed.');

        return redirect()->to('creator/products/' . $productId . '/edit');
    }

    private function nullablePost(string $field): ?string
    {
        $value = $this->request->getPost($field);

        return is_string($value) && $value !== '' ? $value : null;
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
}
