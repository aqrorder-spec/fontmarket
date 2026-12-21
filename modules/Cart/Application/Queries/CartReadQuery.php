<?php

declare(strict_types=1);

namespace Modules\Cart\Application\Queries;

use Modules\Cart\Application\Contracts\CartReadQueryInterface;
use Modules\Cart\Application\DTO\CartItemView;
use Modules\Cart\Application\DTO\CartView;
use Modules\Cart\Domain\Contracts\CartItemRepositoryInterface;
use Modules\Cart\Domain\Contracts\CartProductProjectionInterface;
use Modules\Cart\Domain\Contracts\CartRepositoryInterface;
use Modules\Catalog\Application\Contracts\ProductPricingQueryInterface;
use Modules\Catalog\Application\DTO\ProductLicenseOptionSummary;
use Modules\License\Application\Contracts\LicenseOptionQueryInterface;

/**
 * Buyer-scoped cart read side (CHK-001/CHK-002; PRD §6.5) — the page behind
 * GET /cart.
 *
 * Price revalidation discipline (CHK-001 spirit / CHK-002):
 *   - unit prices are resolved LIVE per product through the frozen Catalog
 *     seam (ProductPricingQueryInterface::activeOptionsForProduct — one
 *     call per DISTINCT product in the cart), with the base price from the
 *     product-identity projection; nothing is ever read from the cart
 *     tables (they have no price columns — the browser price is never
 *     stored, never trusted);
 *   - every row is REVALIDATED at read time; a stale line (product
 *     unpublished/absent, option deactivated/absent, price no longer
 *     resolvable, or currency drift vs the resolved cart currency) is
 *     surfaced as an inactive row with NULL price fields — the buyer SEES
 *     it; it is never silently priced;
 *   - the subtotal is the server-side sum of the ACTIVE rows' line totals
 *     (integer minor units — never a client sum, never floats; ADR-0010);
 *   - license template display names are resolved through the frozen
 *     License module seam (LicenseOptionQueryInterface), memoized per
 *     template id — exactly how the Catalog module itself resolves them
 *     (PRD §8.3: no direct license_templates reads).
 *
 * Read-only: no authorization gate HERE — the presentation layer is behind
 * the session filter and passes the actor's own user id; cart rows are
 * scoped by that id at the repository level (IDOR floor).
 *
 * @covers CHK-001 CHK-002 CHK-003
 */
final class CartReadQuery implements CartReadQueryInterface
{
    /** Only published products are purchasable (REA-MAP invariant 1). */
    private const STATUS_PUBLISHED = 'published';

    public function __construct(
        private readonly CartRepositoryInterface $carts,
        private readonly CartItemRepositoryInterface $items,
        private readonly CartProductProjectionInterface $products,
        private readonly ProductPricingQueryInterface $pricing,
        private readonly LicenseOptionQueryInterface $licenseTemplates,
    ) {
    }

    public function forUser(int $userId): CartView
    {
        $cart = $this->carts->findForUser($userId);

        if ($cart === null || $cart->id === null) {
            return CartView::empty();
        }

        $cartItems = $this->items->listForCart((int) $cart->id);

        if ($cartItems === []) {
            return CartView::empty();
        }

        // One identity-map read for every distinct product in the cart.
        $productIds = array_values(array_unique(array_map(
            static fn (\Modules\Cart\Domain\Entities\CartItem $item): int => $item->productId,
            $cartItems,
        )));

        $identityMap = $this->products->identityMap($productIds);

        // One live pricing read per distinct PUBLISHED product (spec seam:
        // activeOptionsForProduct — the current server-side truth source).
        $activeOptionsByProduct = [];

        foreach ($identityMap as $productId => $productRow) {
            if (($productRow['status'] ?? '') !== self::STATUS_PUBLISHED) {
                continue;
            }

            $activeOptionsByProduct[(int) $productId] = $this->pricing->activeOptionsForProduct((int) $productId);
        }

        /** @var array<int, string> $templateNames memoized license template display names */
        $templateNames = [];

        $views       = [];
        $subtotal    = 0;

        foreach ($cartItems as $cartItem) {
            $productRow    = $identityMap[$cartItem->productId] ?? null;
            $activeOptions = $activeOptionsByProduct[$cartItem->productId] ?? null;

            $option = $activeOptions === null
                ? null
                : $this->optionById($activeOptions, $cartItem->licenseOptionId);

            $unitPrice = $option === null
                ? null
                : ($option->priceOverrideMinor ?? $productRow['price_amount_minor'] ?? null);

            $currency = $productRow['currency'] ?? null;

            $inactive = $productRow === null
                || ($productRow['status'] ?? '') !== self::STATUS_PUBLISHED
                || $option === null
                || $unitPrice === null
                || $currency === null
                || ($cart->currency !== null && $currency !== $cart->currency);

            if ($inactive) {
                // Stale line: visible, never priced (CHK-001 spirit).
                $views[] = new CartItemView(
                    itemId: (int) ($cartItem->id ?? 0),
                    productId: $cartItem->productId,
                    productSlug: (string) ($productRow['slug'] ?? ''),
                    productDisplayName: (string) ($productRow['display_name'] ?? sprintf('Product #%d', $cartItem->productId)),
                    optionId: $cartItem->licenseOptionId,
                    templateId: null,
                    templateName: '',
                    quantity: $cartItem->quantity,
                    unitPriceMinor: null,
                    lineTotalMinor: null,
                    currency: null,
                    inactive: true,
                );

                continue;
            }

            $unitPrice = (int) $unitPrice;
            $lineTotal = $unitPrice * $cartItem->quantity; // integer minor units (ADR-0010)
            $subtotal += $lineTotal;

            $templateId = $option->licenseTemplateId;

            if (! array_key_exists($templateId, $templateNames)) {
                $templateNames[$templateId] = $this->licenseTemplates->find($templateId)?->name ?? '';
            }

            $views[] = new CartItemView(
                itemId: (int) ($cartItem->id ?? 0),
                productId: $cartItem->productId,
                productSlug: (string) $productRow['slug'],
                productDisplayName: (string) $productRow['display_name'],
                optionId: $cartItem->licenseOptionId,
                templateId: $templateId,
                templateName: (string) $templateNames[$templateId],
                quantity: $cartItem->quantity,
                unitPriceMinor: $unitPrice,
                lineTotalMinor: $lineTotal,
                currency: (string) $currency,
                inactive: false,
            );
        }

        return new CartView($views, $subtotal, $cart->currency, count($views));
    }

    /**
     * @param list<ProductLicenseOptionSummary> $options
     */
    private function optionById(array $options, int $optionId): ?ProductLicenseOptionSummary
    {
        foreach ($options as $option) {
            if ($option->id === $optionId) {
                return $option;
            }
        }

        return null;
    }
}
