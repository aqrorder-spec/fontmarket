<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Cart;

use DateTimeImmutable;
use Modules\Cart\Database\Migrations\CreateCartTables;
use Modules\Cart\Infrastructure\Models\CartItemModel;
use Modules\Cart\Infrastructure\Models\CartModel;
use Modules\Cart\Infrastructure\Repositories\DatabaseCartItemRepository;
use Modules\Cart\Infrastructure\Repositories\DatabaseCartRepository;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Tests\Support\Cart\FixedCartClock;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * Cart repositories against the SQLite `tests` DB group (CHK-001..006;
 * PRD §6.5): one-cart-per-user creation semantics, currency resolution
 * bounded updates, merge upserts with cap, IDOR-safe item scoping, cart
 * invariant maintenance (currency reset on empty), and the TTL cleanup
 * batch (stale carts purged with their items, fresh carts untouched,
 * bounded batches).
 *
 * Staging mirrors the Catalog integration pattern: the Cart migration
 * class is executed directly (FK targets staged first — users/
 * license_templates/catalog tables via CatalogTestDatabase), so the test
 * stays independent of module-migration discovery wiring. The injected
 * FixedCartClock pins every repository timestamp touch.
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004 CHK-006
 */
final class DatabaseCartRepositoryTest extends TestCase
{
    /** Fixed clock: repository touches stamp 2026-12-18 12:00:00. */
    private const CLOCK = '2026-12-18 12:00:00';

    /** TTL cutoff (30 days before the fixed clock). */
    private const CUTOFF = '2026-11-18 12:00:00';

    private DatabaseCartRepository $carts;

    private DatabaseCartItemRepository $items;

    /** @var array<int, string> staged product slugs unique per test method */
    private array $slugs = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (! \Tests\Support\Table::exists('users')) {
            CatalogTestDatabase::ensureUsersTable();
        }
        if (! \Tests\Support\Table::exists('license_templates')) {
            CatalogTestDatabase::ensureLicenseTemplates();
        }
        if (! \Tests\Support\Table::exists('products')) {
            (new CreateCatalogTables())->up();
            CatalogTestDatabase::ensureProductLicenseOptions();
        }

        CatalogTestDatabase::stage([7, 9]);
        CatalogTestDatabase::licenseTemplate(21);

        if (! \Tests\Support\Table::exists('carts')) {
            (new CreateCartTables())->up();
        }

        $clock = new FixedCartClock(self::CLOCK);

        $this->carts = new DatabaseCartRepository(new CartModel(), $clock);
        $this->items = new DatabaseCartItemRepository(new CartItemModel(), $clock);
    }

    protected function tearDown(): void
    {
        if (\Tests\Support\Table::exists('cart_items')) {
            \Tests\Support\Table::clear('cart_items');
            \Tests\Support\Table::clear('carts');
        }

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // carts (CHK-001)
    // ----------------------------------------------------------------

    public function testFindOrCreateCreatesExactlyOneCartPerUser(): void
    {
        $first  = $this->carts->findOrCreateForUser(7, 'USD');
        $second = $this->carts->findOrCreateForUser(7, 'EUR'); // existing wins; no currency change

        self::assertSame((int) $first->id, (int) $second->id, 'One cart row per user (UNIQUE user_id).');
        self::assertSame('USD', $second->currency, 'The already-resolved currency is kept; the guard is the use case\'s.');

        $violated = false;

        try {
            db()->table('carts')->insert([
                'user_id'    => 7,
                'currency'   => 'EUR',
                'created_at' => self::CLOCK,
                'updated_at' => self::CLOCK,
            ]);
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'A second cart row for the same user must be rejected by the unique index.');
    }

    public function testFindForUserReturnsNullWithoutCart(): void
    {
        self::assertNull($this->carts->findForUser(424242));
    }

    public function testUpdateCurrencyIsBoundedToTheCurrencyColumn(): void
    {
        $cart = $this->carts->findOrCreateForUser(7, 'USD');

        $this->carts->updateCurrency((int) $cart->id, null);

        self::assertNull($this->carts->findForUser(7)->currency, 'Null resets the resolved-currency state.');
    }

    // ----------------------------------------------------------------
    // cart items (CHK-003/CHK-004)
    // ----------------------------------------------------------------

    public function testUpsertMergesQuantityAndSaturatesAtCap(): void
    {
        [$productId, $optionId] = $this->stagedProduct('upsert-merge');

        $cartId = (int) $this->carts->findOrCreateForUser(7, 'USD')->id;

        $first  = $this->items->upsertQuantity($cartId, $productId, $optionId, 5, 99);
        $second = $this->items->upsertQuantity($cartId, $productId, $optionId, 10, 99);

        self::assertSame($first, $second, 'Same (cart, product, option) triple upserts one row.');

        $rows = $this->items->listForCart($cartId);

        self::assertCount(1, $rows);
        self::assertSame(15, $rows[0]->quantity);

        $this->items->upsertQuantity($cartId, $productId, $optionId, 90, 99);

        self::assertSame(99, $this->items->listForCart($cartId)[0]->quantity, 'Merged quantity caps at 99.');
    }

    public function testFindItemWithCartIsUserScoped(): void
    {
        [$productId, $optionId] = $this->stagedProduct('idor-scoped');

        $cartId = (int) $this->carts->findOrCreateForUser(7, 'USD')->id;
        $itemId = $this->items->upsertQuantity($cartId, $productId, $optionId, 1, 99);

        self::assertNotNull($this->items->findItemWithCart($itemId, 7));
        self::assertNull($this->items->findItemWithCart($itemId, 9), 'Item ids never leak across users\' carts (IDOR).');
    }

    public function testUpdateQuantityUpdatesOnlyTheQuantity(): void
    {
        [$productId, $optionId] = $this->stagedProduct('qty-update');

        $cartId = (int) $this->carts->findOrCreateForUser(7, 'USD')->id;
        $itemId = $this->items->upsertQuantity($cartId, $productId, $optionId, 2, 99);

        $this->items->updateQuantity($itemId, 7);

        self::assertSame(7, $this->items->listForCart($cartId)[0]->quantity);
    }

    public function testDeleteResetsCartCurrencyWhenCartEmpties(): void
    {
        [$productId, $optionId] = $this->stagedProduct('currency-reset');

        $cartId = (int) $this->carts->findOrCreateForUser(7, 'USD')->id;
        $itemId = $this->items->upsertQuantity($cartId, $productId, $optionId, 1, 99);
        $this->items->delete($itemId);

        self::assertSame([], $this->items->listForCart($cartId));
        self::assertNull($this->carts->findForUser(7)->currency, 'An emptied cart has no resolved currency.');
    }

    public function testDeleteForCartClearsItemsAndCurrency(): void
    {
        [$firstProductId, $firstOptionId]   = $this->stagedProduct('clear-a');
        [$secondProductId, $secondOptionId] = $this->stagedProduct('clear-b');

        $cartId = (int) $this->carts->findOrCreateForUser(7, 'USD')->id;

        $this->items->upsertQuantity($cartId, $firstProductId, $firstOptionId, 1, 99);
        $this->items->upsertQuantity($cartId, $secondProductId, $secondOptionId, 2, 99);

        self::assertSame(2, $this->items->countForCart($cartId));
        self::assertSame(2, $this->items->deleteForCart($cartId));

        self::assertSame(0, $this->items->countForCart($cartId));
        self::assertNull($this->carts->findForUser(7)->currency, 'Clearing resets the resolved currency.');
    }

    public function testTripleUniqueIndexRejectsDuplicateItemRow(): void
    {
        [$productId, $optionId] = $this->stagedProduct('unique-triple');

        $cartId = (int) $this->carts->findOrCreateForUser(7, 'USD')->id;

        db()->table('cart_items')->insert([
            'cart_id'            => $cartId,
            'product_id'         => $productId,
            'license_option_id' => $optionId,
            'quantity'           => 1,
            'created_at'         => self::CLOCK,
            'updated_at'         => self::CLOCK,
        ]);

        $violated = false;

        try {
            db()->table('cart_items')->insert([
                'cart_id'            => $cartId,
                'product_id'         => $productId,
                'license_option_id' => $optionId,
                'quantity'           => 1,
                'created_at'         => self::CLOCK,
                'updated_at'         => self::CLOCK,
            ]);
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'A (cart, product, option) row exists at most once (merge key).');
    }

    // ----------------------------------------------------------------
    // TTL cleanup (CHK-006)
    // ----------------------------------------------------------------

    public function testDeleteOlderThanPurgesStaleCartsWithItemsAndLeavesFresh(): void
    {
        $staleCartId = $this->seedCart(7, 'USD', '2026-11-01 00:00:00');
        $freshCartId = $this->seedCart(9, 'USD', '2026-12-18 12:00:00');

        [$staleProductId, $staleOptionId]         = $this->stagedProduct('ttl-stale');
        [$freshProductId, $freshOptionId]         = $this->stagedProduct('ttl-fresh');

        db()->table('cart_items')->insert([
            'cart_id'            => $staleCartId,
            'product_id'         => $staleProductId,
            'license_option_id' => $staleOptionId,
            'quantity'           => 1,
            'created_at'         => '2026-11-01 00:00:00',
            'updated_at'         => '2026-11-01 00:00:00',
        ]);
        db()->table('cart_items')->insert([
            'cart_id'            => $freshCartId,
            'product_id'         => $freshProductId,
            'license_option_id' => $freshOptionId,
            'quantity'           => 1,
            'created_at'         => '2026-12-18 12:00:00',
            'updated_at'         => '2026-12-18 12:00:00',
        ]);

        $deleted = $this->carts->deleteOlderThan(new DateTimeImmutable(self::CUTOFF), 100);

        self::assertSame(1, $deleted);
        self::assertSame(0, db()->table('carts')->where('id', $staleCartId)->countAllResults(), 'Stale cart purged.');
        self::assertSame(0, db()->table('cart_items')->where('cart_id', $staleCartId)->countAllResults(), 'Items purged with their cart.');
        self::assertSame(1, db()->table('carts')->where('id', $freshCartId)->countAllResults(), 'Fresh cart never touched.');
        self::assertSame(1, db()->table('cart_items')->where('cart_id', $freshCartId)->countAllResults(), 'Fresh cart items never touched.');
    }

    public function testDeleteOlderThanAtExactCutoffKeepsTheCart(): void
    {
        $boundaryCartId = $this->seedCart(7, 'USD', self::CUTOFF);

        $deleted = $this->carts->deleteOlderThan(new DateTimeImmutable(self::CUTOFF), 100);

        self::assertSame(0, $deleted, 'Cutoff is strictly-older-than: the boundary cart survives.');
        self::assertSame(1, db()->table('carts')->where('id', $boundaryCartId)->countAllResults());
    }

    public function testDeleteOlderThanRespectsTheBatchLimit(): void
    {
        for ($userId = 20; $userId <= 22; $userId++) {
            $this->seedCart($userId, 'USD', '2026-11-01 00:00:00');
        }

        $deleted = $this->carts->deleteOlderThan(new DateTimeImmutable(self::CUTOFF), 2);

        self::assertSame(2, $deleted, 'Bounded batch: at most the limit per call.');
        self::assertSame(1, db()->table('carts')->where('user_id >=', 20)->countAllResults(), 'The third stale cart remains for the next run.');
    }

    public function testDeleteOlderThanIsIdempotent(): void
    {
        $this->seedCart(20, 'USD', '2026-11-01 00:00:00');

        $cutoff = new DateTimeImmutable(self::CUTOFF);

        self::assertSame(1, $this->carts->deleteOlderThan($cutoff, 100));
        self::assertSame(0, $this->carts->deleteOlderThan($cutoff, 100), 'Repeated run is a no-op.');
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * Stage a published product with one active license option (unique slug
     * per call so per-method fixtures never collide on UNIQUE(slug)).
     *
     * @return list{int, int} [productId, optionId]
     */
    private function stagedProduct(string $slug): array
    {
        $slug = in_array($slug, $this->slugs, true) ? $slug . '-' . count($this->slugs) : $slug;
        $this->slugs[] = $slug;

        $familyId  = CatalogTestDatabase::family(sprintf('%s Family', $slug));
        $productId = CatalogTestDatabase::product(7, $familyId, $slug, 'published');

        return [$productId, CatalogTestDatabase::licenseOption($productId, 21)];
    }

    /**
     * Direct cart row with an explicit updated_at (TTL fixture; bypasses the
     * model-managed timestamps on purpose).
     */
    private function seedCart(int $userId, ?string $currency, string $updatedAt): int
    {
        // carts.user_id is FK-bound to Shield users — stage the parent row
        // idempotently (the TTL tests use ids 20..22 that setUp does not).
        if (db()->table('users')->select('id')->where('id', $userId)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert(['id' => $userId, 'email' => sprintf('cart-user-%d@example.test', $userId)]);
        }

        db()->table('carts')->insert([
            'user_id'    => $userId,
            'currency'   => $currency,
            'created_at' => $updatedAt,
            'updated_at' => $updatedAt,
        ]);

        return (int) db()->table('carts')->select('id')->where('user_id', $userId)->limit(1)->get()->getRowArray()['id'];
    }

    public function testACartRefreshedBetweenScanAndDeleteIsNotDeleted(): void
    {
        // CART-001 (wave 3): the delete-time cutoff re-check — a cart
        // scanned as stale but TOUCHED before the delete (its buyer added
        // an item / the sweep raced a live session) drops out of the
        // deletion scope: a live cart is never deleted out from under
        // its buyer.
        $staleCartId = $this->seedCart(30, 'USD', '2026-11-01 00:00:00');
        [$productId, $optionId] = $this->stagedProduct('refreshed-drift');

        db()->table('cart_items')->insert([
            'cart_id'            => $staleCartId,
            'product_id'         => $productId,
            'license_option_id' => $optionId,
            'quantity'           => 1,
            'created_at'         => '2026-11-01 00:00:00',
            'updated_at'         => '2026-11-01 00:00:00',
        ]);

        // The drift: the buyer's activity refreshes the cart's updated_at
        // between the repository's scan and its delete-time re-check. The
        // re-selection seam answers the honest stale set — the refreshed
        // cart is gone from it.
        db()->table('carts')->where('id', $staleCartId)->update(['updated_at' => self::CUTOFF]);

        self::assertSame([], $this->carts->staleCartIds([$staleCartId], new DateTimeImmutable(self::CUTOFF)));

        $deleted = $this->carts->deleteOlderThan(new DateTimeImmutable(self::CUTOFF), 100);

        self::assertSame(0, $deleted, 'The refreshed cart is not stale anymore.');
        self::assertSame(1, db()->table('carts')->where('id', $staleCartId)->countAllResults(), 'The live cart stands.');
        self::assertSame(1, db()->table('cart_items')->where('cart_id', $staleCartId)->countAllResults(), 'Its items stand too.');
    }
}
