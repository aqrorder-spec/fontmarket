<?php

declare(strict_types=1);

namespace Tests\Support\Checkout;

use Modules\Cart\Application\Contracts\CartReadQueryInterface;
use Modules\Cart\Application\DTO\CartItemView;
use Modules\Cart\Application\DTO\CartView;

/**
 * Test double for the FROZEN Cart module seam consumed by Checkout
 * (CartReadQueryInterface — PRD §8.3 read contract): returns a scripted
 * cart view so InitiateCheckout unit tests never depend on the Cart
 * module's own repositories.
 */
final class StubCartReadQuery implements CartReadQueryInterface
{
    public function __construct(private readonly CartView $view)
    {
    }

    /**
     * Convenience fixture builder: a two-line cart (2500 x1 + 1000 x2,
     * subtotal 4500) with per-line inactive control and an optional cart
     * currency override (unsupported-currency lanes pass e.g. 'EUR').
     * Returns a STUB (self-wrapped) so it can be passed straight into the
     * test helper.
     *
     * @param array{firstInactive?: bool, secondInactive?: bool, empty?: bool, currency?: string} $flags
     */
    public static function cart(array $flags = []): self
    {
        return new self(self::view($flags));
    }

    /**
     * @param array{firstInactive?: bool, secondInactive?: bool, empty?: bool, currency?: string} $flags
     */
    private static function view(array $flags): CartView
    {
        if (! empty($flags['empty'])) {
            return CartView::empty();
        }

        $currency = $flags['currency'] ?? 'USD';

        $items = [
            new CartItemView(
                itemId: 11,
                productId: 101,
                productSlug: 'first-font',
                productDisplayName: 'First Font',
                optionId: 21,
                templateId: 301,
                templateName: 'Desktop License',
                quantity: 1,
                unitPriceMinor: 2500,
                lineTotalMinor: 2500,
                currency: $currency,
                inactive: (bool) ($flags['firstInactive'] ?? false),
            ),
            new CartItemView(
                itemId: 12,
                productId: 102,
                productSlug: 'second-font',
                productDisplayName: 'Second Font',
                optionId: 22,
                templateId: 302,
                templateName: 'Webfont License',
                quantity: 2,
                unitPriceMinor: 1000,
                lineTotalMinor: 2000,
                currency: $currency,
                inactive: (bool) ($flags['secondInactive'] ?? false),
            ),
        ];

        $active = array_values(array_filter($items, static fn (CartItemView $item): bool => ! $item->inactive));
        $subtotal = array_sum(array_map(static fn (CartItemView $item): int => (int) ($item->lineTotalMinor ?? 0), $active));

        return new CartView($items, $subtotal, $active === [] ? null : $currency, count($items));
    }

    public function forUser(int $userId): CartView
    {
        return $this->view;
    }
}
