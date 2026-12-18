<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Modules\Catalog\Domain\Enums\Classification;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Creator glyph/language metadata surface (CAT-004, SHOULD):
 *
 *   POST /creator/products/{id}/metadata   save metadata (source recorded)
 *
 * The form posts comma/space-separated lists which this controller splits
 * into string lists — the SaveFontMetadata use case owns JSON-shape
 * validation and the metadata_source stamp ('creator_input').
 *
 * @covers CAT-004
 */
final class CreatorFontMetadataController extends Controller
{
    public function save(int $productId): ResponseInterface
    {
        $classification = (string) $this->request->getPost('classification');

        if (! in_array($classification, Classification::caseValues(), true)) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['classification' => 'Choose a valid classification.']);
        }

        try {
            service('saveFontMetadata')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                [
                    'classification'      => $classification,
                    'variableAxes'        => $this->splitList('variable_axes'),
                    'supportedScripts'    => $this->splitList('supported_scripts'),
                    'supportedLanguages'  => $this->splitList('supported_languages'),
                    'glyphCoverage'      => null,
                    'opentypeFeatures'    => $this->splitList('opentype_features'),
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
        } catch (\InvalidArgumentException $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['metadata' => $exception->getMessage()]);
        }

        service('session')->setFlashdata('creatorProductsNotice', 'Metadata saved (source: creator input).');

        return redirect()->to('creator/products/' . $productId . '/edit');
    }

    /**
     * Comma/space-separated input => string list; null when empty.
     *
     * @return list<string>|null
     */
    private function splitList(string $field): ?array
    {
        $value = $this->request->getPost($field);

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $items = preg_split('/[\s,]+/u', trim($value)) ?: [];
        $items = array_values(array_filter($items, static fn (string $item): bool => $item !== ''));

        return $items === [] ? null : $items;
    }

    /** Fallback guest context when the session filter failed to resolve one. */
    private function guestActor(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(null, 'guest', [], [], 'req_guest');
    }
}
