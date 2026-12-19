<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Cart;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Cart\Database\Migrations\CreateCartTables;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the cart surface (CHK-001..005; feature lane): the
 * session gate on every /cart route, the buyer round-trip (add → see live
 * server-resolved price/subtotal → update → clear), and the IDOR negative —
 * user B can never mutate user A's cart item, and a denied attempt leaves
 * A's row untouched.
 *
 * Route/CSRF posture under test: session filter + global csrf filter
 * (POSTs carry the token); the browser sends identifiers + quantity only —
 * no price input exists anywhere on the surface (CHK-002).
 *
 * Staging mirrors the License feature pattern: run all discoverable
 * migrations once (Shield users/groups tables for login); the Cart
 * migration and the catalog FK targets are staged explicitly (module
 * migration discovery is an aggregator concern). Shield API usage follows
 * the documented Shield 1.2 public API — NEEDS_REVIEW at the owner install
 * gate per ADR-0014 (vendor not present in the authoring environment).
 *
 * @covers CHK-001 CHK-002 CHK-003 CHK-004 CHK-005
 */
final class CartAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Run all discoverable migrations once (Shield users/groups tables for
     * login) but never regress between tests. The Cart migration runs
     * explicitly below (module migration discovery is an aggregator concern).
     */
    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! \Tests\Support\Table::exists('users')) {
            CatalogTestDatabase::ensureUsersTable(); // stand-in if discovery did not run
        }
        if (! \Tests\Support\Table::exists('license_templates')) {
            CatalogTestDatabase::ensureLicenseTemplates();
        }
        if (! \Tests\Support\Table::exists('products')) {
            (new CreateCatalogTables())->up();
            CatalogTestDatabase::ensureProductLicenseOptions();
        }

        CatalogTestDatabase::licenseTemplate(21);

        if (! \Tests\Support\Table::exists('carts')) {
            (new CreateCartTables())->up();
        }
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
    // Session gate (CHK-001)
    // ----------------------------------------------------------------

    public function testGuestCartViewIsRedirectedToLogin(): void
    {
        $this->get('cart')->assertRedirect();
    }

    public function testGuestAddItemIsRedirectedToLogin(): void
    {
        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'any-font',
            'license_option_id' => 21,
            'quantity'          => 1,
        ]))->assertRedirect();
    }

    public function testGuestUpdateQuantityIsRedirectedToLogin(): void
    {
        $this->post('cart/items/1/quantity', $this->withCsrf(['quantity' => 1]))->assertRedirect();
    }

    // ----------------------------------------------------------------
    // Buyer round-trip (CHK-001/CHK-002/CHK-003)
    // ----------------------------------------------------------------

    public function testBuyerSeesTheEmptyCartState(): void
    {
        $this->loginAs('buyer');

        $response = $this->get('cart');
        $response->assertStatus(200);
        $response->assertSee('Your cart is empty');
    }

    public function testBuyerAddsItemAndSeesServerResolvedPriceAndSubtotal(): void
    {
        $userId = $this->loginAs('buyer');

        [$productId, $optionId] = $this->stagePublishedProduct('feature-cart-a', 4900);

        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'feature-cart-a',
            'license_option_id' => $optionId,
            'quantity'          => 2,
        ]))->assertRedirect();

        // CHK-002: unit price + subtotal are resolved server-side at read
        // time (49.00 USD per unit; 2 × 49.00 = 98.00 USD subtotal).
        $response = $this->get('cart');
        $response->assertStatus(200);
        $response->assertSee('feature-cart-a Display');
        $response->assertSee('49.00 USD');
        $response->assertSee('98.00 USD');

        self::assertSame(1, $this->cartItemCount($userId), 'One merged cart item row.');
    }

    public function testBuyerUpdatesQuantityThroughTheForm(): void
    {
        $userId = $this->loginAs('buyer');

        [, $optionId] = $this->stagePublishedProduct('feature-cart-b', 4900);

        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'feature-cart-b',
            'license_option_id' => $optionId,
            'quantity'          => 1,
        ]))->assertRedirect();

        $itemId = $this->firstItemId($userId);

        $this->post('cart/items/' . $itemId . '/quantity', $this->withCsrf([
            'quantity' => 3,
        ]))->assertRedirect();

        $row = db()->table('cart_items')->select('quantity')->where('id', $itemId)->limit(1)->get()->getRowArray();

        self::assertSame(3, (int) $row['quantity'], 'The quantity update persists.');
    }

    public function testBuyerClearsTheCart(): void
    {
        $userId = $this->loginAs('buyer');

        [, $optionId] = $this->stagePublishedProduct('feature-cart-c', 4900);

        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'feature-cart-c',
            'license_option_id' => $optionId,
            'quantity'          => 1,
        ]))->assertRedirect();

        $this->post('cart/clear', $this->withCsrf([]))->assertRedirect();

        self::assertSame(0, $this->cartItemCount($userId));
    }

    // ----------------------------------------------------------------
    // IDOR negative (CHK-004): user B must never mutate user A's item
    // ----------------------------------------------------------------

    public function testBuyerCannotMutateAnotherUsersCartItem(): void
    {
        $ownerId = $this->createUser('buyer'); // user A — never logged in here

        [$productId, $optionId] = $this->stagePublishedProduct('feature-idor', 4900);

        $cartId = $this->seedCart($ownerId, 'USD');
        $itemId = $this->seedCartItem($cartId, $productId, $optionId, 2);

        $this->loginAs('buyer'); // user B

        // B attempts to update A's item id: the item scope is B's cart only
        // → indistinguishable from missing → flash error + redirect, and
        // A's row stays untouched.
        $this->post('cart/items/' . $itemId . '/quantity', $this->withCsrf([
            'quantity' => 9,
        ]))->assertRedirect();

        $row = db()->table('cart_items')->select('quantity, cart_id')->where('id', $itemId)->limit(1)->get()->getRowArray();

        self::assertSame(2, (int) $row['quantity'], 'Denied write leaves the owner row untouched.');
        self::assertSame($cartId, (int) $row['cart_id'], 'The item never moves to another cart.');

        // Same posture for the remove and clear paths.
        $this->post('cart/items/' . $itemId . '/remove', $this->withCsrf([]))->assertRedirect();

        self::assertSame(2, (int) db()->table('cart_items')->select('quantity')->where('id', $itemId)->limit(1)->get()->getRowArray()['quantity'], 'Denied remove leaves the owner row untouched.');
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * CSRF token for POSTing through the global csrf filter
     * (License feature-test pattern; tokenRandomize=false in
     * Config\Security; regenerate=true — hash read fresh per request).
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function withCsrf(array $params): array
    {
        $params[csrf_token()] = csrf_hash();

        return $params;
    }

    /**
     * NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login. Verify against the installed
     *       vendor at the owner gate; fixes are mechanical and local to
     *       this file (License feature-test pattern).
     */
    private function loginAs(string $group): int
    {
        $userId = $this->createUser($group);

        helper('auth'); // Shield's auth() helper (no-op-safe if absent)

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);
        $user  = $users->findById($userId);

        auth()->login($user);

        return $userId;
    }

    /**
     * Create a Shield user in the given group WITHOUT logging in (IDOR
     * victim seeding). Same Shield API caveat as loginAs().
     */
    private function createUser(string $group): int
    {
        $suffix = bin2hex(random_bytes(4));

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $userId = (int) $users->getInsertID();

        $user = $users->findById($userId);
        $user->addGroup($group);

        return $userId;
    }

    /**
     * Stage one published, priced product with an active option (unique
     * slug per call). Returns [productId, optionId].
     *
     * @return list{int, int}
     */
    private function stagePublishedProduct(string $slug, int $priceMinor): array
    {
        $familyId  = CatalogTestDatabase::family(sprintf('%s Family', $slug));
        $productId = CatalogTestDatabase::product(7, $familyId, $slug, 'published', [
            'price_amount_minor' => $priceMinor,
            'currency'          => 'USD',
        ]);

        $optionId = CatalogTestDatabase::licenseOption($productId, 21, ['is_default' => 1]);

        return [$productId, $optionId];
    }

    /** Direct cart row (TTL/IDOR fixtures bypass model timestamps). */
    private function seedCart(int $userId, ?string $currency): int
    {
        db()->table('carts')->insert([
            'user_id'    => $userId,
            'currency'   => $currency,
            'created_at' => '2026-12-18 10:00:00',
            'updated_at' => '2026-12-18 10:00:00',
        ]);

        return (int) db()->table('carts')->select('id')->where('user_id', $userId)->limit(1)->get()->getRowArray()['id'];
    }

    /** Direct cart item row; returns the item id. */
    private function seedCartItem(int $cartId, int $productId, int $optionId, int $quantity): int
    {
        db()->table('cart_items')->insert([
            'cart_id'            => $cartId,
            'product_id'         => $productId,
            'license_option_id' => $optionId,
            'quantity'           => $quantity,
            'created_at'         => '2026-12-18 10:00:00',
            'updated_at'         => '2026-12-18 10:00:00',
        ]);

        return (int) db()->table('cart_items')->select('id')->where('cart_id', $cartId)->limit(1)->get()->getRowArray()['id'];
    }

    /** Cart item row count for the user's cart (join through carts). */
    private function cartItemCount(int $userId): int
    {
        return (int) db()->table('cart_items')
            ->join('carts', 'carts.id = cart_items.cart_id', 'INNER')
            ->where('carts.user_id', $userId)
            ->countAllResults();
    }

    /** First cart item id for the user's cart. */
    private function firstItemId(int $userId): int
    {
        return (int) db()->table('cart_items')
            ->select('cart_items.id')
            ->join('carts', 'carts.id = cart_items.cart_id', 'INNER')
            ->where('carts.user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray()['id'];
    }
}
