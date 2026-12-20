<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Cart;

use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Modules\Cart\Application\Commands\AddItemToCart;
use Modules\Cart\Domain\Exceptions\CurrencyMismatch;
use Modules\Cart\Domain\Exceptions\ProductNotPurchasable;
use Modules\Cart\Domain\Exceptions\QuantityOutOfRange;
use Tests\Support\Cart\InMemoryCartRepository;
use Tests\Support\Cart\InMemoryCartItemRepository;
use Tests\Support\Cart\StubProductPricingQuery;
use Tests\Support\Cart\StubPublishedProductQuery;
use Tests\Support\TestCase;

/**
 * AddItemToCart use case (CHK-001/002/003; PRD §6.5) on the unit lane with
 * in-memory repositories and stubbed frozen Catalog seams: server-side
 * purchasability validation, lazy cart creation with first-item currency
 * resolution, single-currency guard, merge upsert with cap, quantity floor,
 * and the ownership (IDOR) gate.
 *
 * @covers LIC-002 CHK-001 CHK-002 CHK-003
 */
final class AddItemToCartTest extends TestCase
{
    private const USER = 7;

    public function testAddCreatesCartWithItemCurrencyAndReturnsItemId(): void
    {
        [$command, $carts, $items] = $this->command();

        $itemId = $command->handle(self::USER, 'font-a', 21, 1);

        $cart = $carts->findForUser(self::USER);

        self::assertGreaterThan(0, $itemId);
        self::assertNotNull($cart, 'A cart is created lazily on the first add.');
        self::assertSame('USD', $cart->currency, 'carts.currency is resolved from the first item.');

        $rows = $items->listForCart((int) $cart->id);

        self::assertCount(1, $rows);
        self::assertSame($itemId, (int) $rows[0]->id);
        self::assertSame(1, $rows[0]->quantity);
    }

    public function testReAddingSameProductAndOptionMergesQuantity(): void
    {
        [$command, , $items] = $this->command();

        $first  = $command->handle(self::USER, 'font-a', 21, 2);
        $second = $command->handle(self::USER, 'font-a', 21, 3);

        $rows = $items->listForCart(1);

        self::assertSame($first, $second, 'Same (product, option) upserts one row (merge key).');
        self::assertCount(1, $rows);
        self::assertSame(5, $rows[0]->quantity);
    }

    public function testUpsertSaturatesAtQuantityCap(): void
    {
        [$command, , $items] = $this->command();

        $command->handle(self::USER, 'font-a', 21, 60);
        $command->handle(self::USER, 'font-a', 21, 60);

        $rows = $items->listForCart(1);

        self::assertSame(99, $rows[0]->quantity, 'Merged quantity caps at CartRules::QUANTITY_MAX.');
    }

    public function testQuantityOutsideBoundsIsRejected(): void
    {
        [$command] = $this->command();

        foreach ([0, 100, -1] as $quantity) {
            try {
                $command->handle(self::USER, 'font-a', 21, $quantity);
                $this->fail(sprintf('Quantity %d must be rejected.', $quantity));
            } catch (QuantityOutOfRange) {
                // expected domain floor
            }
        }

        self::assertTrue(true, 'All out-of-range quantities rejected.');
    }

    public function testUnknownSlugIsNotPurchasable(): void
    {
        [$command] = $this->command();

        $this->expectException(ProductNotPurchasable::class);

        $command->handle(self::USER, 'ghost-font', 21, 1);
    }

    public function testInactiveOptionIsNotPurchasable(): void
    {
        // Option exists for the product but is deactivated on the pricing seam.
        $products = new StubPublishedProductQuery([
            'font-a' => StubPublishedProductQuery::detail('font-a'),
        ]);
        $pricing = new StubProductPricingQuery([
            101 => [StubProductPricingQuery::option(101, ['id' => 21, 'isActive' => false])],
        ]);

        $command = new AddItemToCart(
            new InMemoryCartRepository(),
            new InMemoryCartItemRepository(),
            $products,
            $pricing,
            Authorizer::forActor($this->actorContext(self::USER)),
        );

        $this->expectException(ProductNotPurchasable::class);

        $command->handle(self::USER, 'font-a', 21, 1);
    }

    public function testForeignCurrencyItemIsRejected(): void
    {
        $products = new StubPublishedProductQuery([
            'font-a'   => StubPublishedProductQuery::detail('font-a'),
            'font-eur' => StubPublishedProductQuery::detail('font-eur', ['id' => 102, 'currency' => 'EUR']),
        ]);
        $pricing = new StubProductPricingQuery([
            101 => [StubProductPricingQuery::option(101)],
            102 => [StubProductPricingQuery::option(102, ['id' => 21, 'currency' => 'EUR'])],
        ]);

        [$command] = $this->command($products, $pricing);

        $command->handle(self::USER, 'font-a', 21, 1);

        $this->expectException(CurrencyMismatch::class);

        $command->handle(self::USER, 'font-eur', 21, 1);
    }

    public function testUnpricedConfigurationIsNotPurchasable(): void
    {
        $products = new StubPublishedProductQuery([
            'font-free' => StubPublishedProductQuery::detail('font-free', [
                'id'                => 103,
                'price_amount_minor' => null,
                'currency'          => null,
            ]),
        ]);
        $pricing = new StubProductPricingQuery([
            103 => [StubProductPricingQuery::option(103, ['id' => 21, 'currency' => null])],
        ]);

        $command = new AddItemToCart(
            new InMemoryCartRepository(),
            new InMemoryCartItemRepository(),
            $products,
            $pricing,
            Authorizer::forActor($this->actorContext(self::USER)),
        );

        $this->expectException(ProductNotPurchasable::class);

        $command->handle(self::USER, 'font-free', 21, 1);
    }

    public function testActorCannotAddToAnotherUsersCart(): void
    {
        [$command] = $this->command();

        $this->expectException(AuthorizationDeniedException::class);

        $command->handle(9, 'font-a', 21, 1);
    }

    /**
     * Compose the command with in-memory fakes and the stubbed Catalog
     * seams; the default fixture is one published USD product with one
     * active option.
     *
     * @return array{AddItemToCart, InMemoryCartRepository, InMemoryCartItemRepository}
     */
    private function command(
        ?StubPublishedProductQuery $products = null,
        ?StubProductPricingQuery $pricing = null,
    ): array {
        $products ??= new StubPublishedProductQuery([
            'font-a' => StubPublishedProductQuery::detail('font-a'),
        ]);
        $pricing ??= new StubProductPricingQuery([
            101 => [StubProductPricingQuery::option(101, ['id' => 21])],
        ]);

        $carts = new InMemoryCartRepository();
        $items = new InMemoryCartItemRepository([], $carts);

        $command = new AddItemToCart(
            $carts,
            $items,
            $products,
            $pricing,
            Authorizer::forActor($this->actorContext(self::USER)),
        );

        return [$command, $carts, $items];
    }
}
