<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Cart;

use Modules\Cart\Application\Queries\CartReadQuery;
use Tests\Support\Cart\FakeCartProductProjection;
use Tests\Support\Cart\InMemoryCartRepository;
use Tests\Support\Cart\InMemoryCartItemRepository;
use Tests\Support\Cart\StubProductPricingQuery;
use Tests\Support\Catalog\StubLicenseOptionQuery;
use Tests\Support\TestCase;

/**
 * CartReadQuery read side (CHK-001/CHK-002; PRD §6.5) on the unit lane:
 * LIVE server-side price resolution, subtotal as the server-side sum,
 * template names through the License seam, and the revalidation contract —
 * stale/unpriced/drifted lines surface as inactive rows and are never
 * silently priced.
 *
 * @covers CHK-001 CHK-002
 */
final class CartReadQueryTest extends TestCase
{
    private const USER = 7;

    public function testSubtotalIsServerSideSumOfActiveLines(): void
    {
        $view = $this->query([
            ['cart_id' => 1, 'product_id' => 101, 'license_option_id' => 21, 'quantity' => 2],
            ['cart_id' => 1, 'product_id' => 102, 'license_option_id' => 22, 'quantity' => 1],
        ])->forUser(self::USER);

        self::assertSame(12300, $view->subtotalMinor, 'Subtotal = 2×4900 (base) + 1×2500 (override), server-side.');
        self::assertSame('USD', $view->currency);
        self::assertSame(2, $view->itemCount);

        self::assertSame(4900, $view->items[0]->unitPriceMinor);
        self::assertSame(9800, $view->items[0]->lineTotalMinor);
        self::assertSame('Desktop License', $view->items[0]->templateName);
        self::assertFalse($view->items[0]->inactive);

        self::assertSame(2500, $view->items[1]->unitPriceMinor, 'Option price override wins over the product base price.');
        self::assertSame(2500, $view->items[1]->lineTotalMinor);
        self::assertSame('Web License', $view->items[1]->templateName);
    }

    public function testDeactivatedOptionSurfacesAsInactiveRow(): void
    {
        $view = $this->query(
            [['cart_id' => 1, 'product_id' => 101, 'license_option_id' => 21, 'quantity' => 1]],
            [101 => [StubProductPricingQuery::option(101, ['id' => 21, 'isActive' => false])]],
        )->forUser(self::USER);

        self::assertTrue($view->items[0]->inactive, 'Stale option is visible, never priced.');
        self::assertNull($view->items[0]->unitPriceMinor);
        self::assertNull($view->items[0]->lineTotalMinor);
        self::assertSame(0, $view->subtotalMinor, 'Inactive rows are excluded from the subtotal.');
    }

    public function testUnpublishedProductSurfacesAsInactiveRow(): void
    {
        $projection = new FakeCartProductProjection([
            101 => FakeCartProductProjection::row(['status' => 'draft']),
        ]);

        $view = $this->query(
            [['cart_id' => 1, 'product_id' => 101, 'license_option_id' => 21, 'quantity' => 1]],
            null,
            $projection,
        )->forUser(self::USER);

        self::assertTrue($view->items[0]->inactive);
        self::assertSame(0, $view->subtotalMinor);
    }

    public function testUnknownProductSurfacesAsInactiveRow(): void
    {
        $view = $this->query(
            [['cart_id' => 1, 'product_id' => 103, 'license_option_id' => 21, 'quantity' => 1]],
        )->forUser(self::USER);

        self::assertTrue($view->items[0]->inactive);
        self::assertSame('Product #103', $view->items[0]->productDisplayName, 'Fallback label for a vanished product.');
    }

    public function testCurrencyDriftSurfacesAsInactiveRow(): void
    {
        $projection = new FakeCartProductProjection([
            101 => FakeCartProductProjection::row(['currency' => 'EUR']),
        ]);

        $view = $this->query(
            [['cart_id' => 1, 'product_id' => 101, 'license_option_id' => 21, 'quantity' => 1]],
            [101 => [StubProductPricingQuery::option(101, ['id' => 21, 'currency' => 'EUR'])]],
            $projection,
        )->forUser(self::USER);

        self::assertTrue($view->items[0]->inactive, 'Item currency drifted from the resolved cart currency (USD).');
        self::assertSame(0, $view->subtotalMinor);
    }

    public function testUnpricedProductSurfacesAsInactiveRow(): void
    {
        $projection = new FakeCartProductProjection([
            101 => FakeCartProductProjection::row(['price_amount_minor' => null]),
        ]);

        $view = $this->query(
            [['cart_id' => 1, 'product_id' => 101, 'license_option_id' => 21, 'quantity' => 1]],
            [101 => [StubProductPricingQuery::option(101, ['id' => 21, 'priceOverride' => null])]],
            $projection,
        )->forUser(self::USER);

        self::assertTrue($view->items[0]->inactive, 'No resolvable price — never silently priced.');
        self::assertNull($view->items[0]->unitPriceMinor);
    }

    public function testAbsentCartYieldsEmptyView(): void
    {
        $view = $this->query([])->forUser(424242);

        self::assertSame([], $view->items);
        self::assertSame(0, $view->subtotalMinor);
        self::assertNull($view->currency);
        self::assertSame(0, $view->itemCount);
    }

    public function testCartWithoutItemsYieldsEmptyView(): void
    {
        $view = $this->query([])->forUser(self::USER);

        self::assertSame([], $view->items);
        self::assertSame(0, $view->itemCount);
    }

    /**
     * Compose the query with the default fixture (two published USD
     * products with active options) plus the given variations.
     *
     * @param list<array{cart_id?: int, product_id?: int, license_option_id?: int, quantity?: int}> $itemSeed
     * @param array<int, list<\Modules\Catalog\Application\DTO\ProductLicenseOptionSummary>>|null $optionsByProduct
     */
    private function query(array $itemSeed, ?array $optionsByProduct = null, ?FakeCartProductProjection $projection = null): CartReadQuery
    {
        $optionsByProduct ??= [
            101 => [StubProductPricingQuery::option(101, ['id' => 21, 'priceOverride' => null])],
            102 => [StubProductPricingQuery::option(102, ['id' => 22, 'templateId' => 2, 'priceOverride' => 2500])],
        ];

        $projection ??= new FakeCartProductProjection([
            101 => FakeCartProductProjection::row(['slug' => 'font-a', 'display_name' => 'Font A']),
            102 => FakeCartProductProjection::row([
                'slug'        => 'font-b',
                'display_name' => 'Font B',
                'price_amount_minor' => 5000,
            ]),
        ]);

        return new CartReadQuery(
            $this->cartWithCurrency('USD'),
            new InMemoryCartItemRepository($itemSeed),
            $projection,
            new StubProductPricingQuery($optionsByProduct),
            new StubLicenseOptionQuery([
                ['id' => 1, 'name' => 'Desktop License'],
                ['id' => 2, 'name' => 'Web License'],
            ]),
        );
    }

    private function cartWithCurrency(string $currency): InMemoryCartRepository
    {
        return new InMemoryCartRepository([
            ['user_id' => self::USER, 'currency' => $currency],
        ]);
    }
}
