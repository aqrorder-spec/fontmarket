<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Cart;

use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Modules\Cart\Application\Commands\UpdateItemQuantity;
use Modules\Cart\Domain\Exceptions\CartItemNotFound;
use Modules\Cart\Domain\Exceptions\QuantityOutOfRange;
use Tests\Support\Cart\InMemoryCartRepository;
use Tests\Support\Cart\InMemoryCartItemRepository;
use Tests\Support\TestCase;

/**
 * UpdateItemQuantity use case (CHK-003/004; PRD §6.5) on the unit lane with
 * in-memory repositories: quantity bounds (0 = delete), IDOR-safe item
 * scoping through the user's own cart, and the ownership gate.
 *
 * @covers CHK-003 CHK-004
 */
final class UpdateItemQuantityTest extends TestCase
{
    private const OWNER    = 7;

    private const INTRUDER = 9;

    private InMemoryCartRepository $carts;

    private InMemoryCartItemRepository $items;

    protected function setUp(): void
    {
        parent::setUp();

        $this->carts = new InMemoryCartRepository();
        $this->carts->findOrCreateForUser(self::OWNER, 'USD');

        $this->items = new InMemoryCartItemRepository([
            ['cart_id' => 1, 'product_id' => 101, 'license_option_id' => 21, 'quantity' => 2],
        ], $this->carts);
    }

    public function testUpdatesQuantityWithinBounds(): void
    {
        $this->command(self::OWNER)->handle(self::OWNER, 1, 5);

        $rows = $this->items->listForCart(1);

        self::assertCount(1, $rows);
        self::assertSame(5, $rows[0]->quantity);
    }

    public function testZeroDeletesTheItem(): void
    {
        $this->command(self::OWNER)->handle(self::OWNER, 1, 0);

        self::assertSame([], $this->items->listForCart(1), 'Quantity 0 is the explicit delete signal.');
    }

    public function testNegativeQuantityIsRejected(): void
    {
        $this->expectException(QuantityOutOfRange::class);

        $this->command(self::OWNER)->handle(self::OWNER, 1, -1);
    }

    public function testQuantityAboveCapIsRejected(): void
    {
        $this->expectException(QuantityOutOfRange::class);

        $this->command(self::OWNER)->handle(self::OWNER, 1, 100);
    }

    public function testUnknownItemIsNotFound(): void
    {
        $this->expectException(CartItemNotFound::class);

        $this->command(self::OWNER)->handle(self::OWNER, 424242, 1);
    }

    public function testItemOfAnotherUsersCartIsNotFound(): void
    {
        // Item #1 belongs to the owner's cart; user 9's own cart does not
        // contain it (and user 9 has no cart at all) — indistinguishable
        // from a missing item: CartItemNotFound, never a cross-cart write.
        $this->expectException(CartItemNotFound::class);

        $this->command(self::INTRUDER)->handle(self::INTRUDER, 1, 3);
    }

    public function testActorCannotUpdateAnotherUsersCart(): void
    {
        $this->expectException(AuthorizationDeniedException::class);

        $this->command(self::OWNER)->handle(self::INTRUDER, 1, 3);
    }

    private function command(int $actorUserId): UpdateItemQuantity
    {
        return new UpdateItemQuantity(
            $this->items,
            Authorizer::forActor($this->actorContext($actorUserId)),
        );
    }
}
