<?php

declare(strict_types=1);

namespace Modules\Catalog\Presentation;

use CodeIgniter\Controller;
use CodeIgniter\HTTP\ResponseInterface;
use Common\Authorization\AuthorizationDeniedException;
use Common\Money\Money;
use Common\Money\SupportedCurrencies;
use Modules\Catalog\Domain\Exceptions\InvalidLicenseOption;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;

/**
 * Creator pricing + license option surface (CAT-006):
 *
 *   POST /creator/products/{id}/pricing   save price + license options
 *
 * Price arrives as a decimal string and is converted server-side to
 * integer minor units via Common\Money\Money (never trusting client math,
 * FRONTEND-DATA-01); license options are validated against the License
 * module seam inside the SetProductPricing use case.
 *
 * The active template list for the form is read through the same frozen
 * License seam (LicenseOptionQueryInterface::listActive).
 *
 * @covers CAT-006
 */
final class CreatorProductPricingController extends Controller
{
    public function save(int $productId): ResponseInterface
    {
        $price = trim((string) $this->request->getPost('price'));
        $currency = strtoupper(trim((string) $this->request->getPost('currency')));

        $rules = [
            'price'    => ['label' => 'Price', 'rules' => 'permit_empty|decimal'],
            'currency' => ['label' => 'Currency', 'rules' => 'permit_empty|in_list[IDR,USD]'],
        ];

        if (! $this->validate($rules)) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', $this->validator->getErrors());
        }

        try {
            $priceInput = $this->priceInput($price, $currency);
            $options    = $this->optionsInput((array) $this->request->getPost('options'));

            service('setProductPricing')->handle(
                service('actorContext') ?? $this->guestActor(),
                $productId,
                $priceInput,
                $options,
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
        } catch (InvalidLicenseOption $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['options' => $exception->getMessage()]);
        } catch (\InvalidArgumentException $exception) {
            return redirect()->to('creator/products/' . $productId . '/edit')
                ->with('errors', ['price' => $exception->getMessage()]);
        }

        service('session')->setFlashdata('creatorProductsNotice', 'Pricing and license options saved.');

        return redirect()->to('creator/products/' . $productId . '/edit');
    }

    // ------------------------------------------------------------------
    // Input shaping (identifiers + validated values; server-side math only)
    // ------------------------------------------------------------------

    /**
     * @return array{priceMinor?: int|null, currency?: string|null}
     */
    private function priceInput(string $price, string $currency): array
    {
        if ($price === '' && $currency === '') {
            return ['priceMinor' => null, 'currency' => null];
        }

        // Money::fromDecimal validates the pair (ADR-0010: int minor units)
        // and SupportedCurrencies enforces the marketplace allowlist
        // (owner decision 2026-12-22: IDR/USD) on the server side.
        SupportedCurrencies::assertSupported($currency);
        $money = Money::fromDecimal($price, $currency);

        return ['priceMinor' => $money->minor, 'currency' => $money->currency];
    }

    /**
     * options[template_id][price|is_default|is_active] form shape into the
     * use-case input list.
     *
     * @param array<string, mixed> $raw
     *
     * @return list<array{templateId: int, priceOverrideMinor?: int|null, isDefault?: bool, isActive?: bool}>
     */
    private function optionsInput(array $raw): array
    {
        $options = [];

        foreach ($raw as $templateId => $values) {
            if (! is_numeric($templateId) || ! is_array($values)) {
                continue;
            }

            $override = $values['price'] ?? null;

            $options[] = [
                'templateId'         => (int) $templateId,
                'priceOverrideMinor' => $this->overrideMinor($override),
                'isDefault'          => ! empty($values['is_default']),
                'isActive'           => ! array_key_exists('is_active', $values) || ! empty($values['is_active']),
            ];
        }

        return $options;
    }

    private function overrideMinor(mixed $override): ?int
    {
        if (! is_string($override) || trim($override) === '') {
            return null;
        }

        $decimal = trim($override);

        if (preg_match('/^\d+(\.\d{1,2})?$/', $decimal) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid price override "%s".', $decimal));
        }

        [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '0');

        return (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
    }

    /** Fallback guest context when the session filter failed to resolve one. */
    private function guestActor(): \Common\Authorization\ActorContext
    {
        return new \Common\Authorization\ActorContext(null, 'guest', [], [], 'req_guest');
    }
}
