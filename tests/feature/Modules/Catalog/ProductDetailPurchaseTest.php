<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Cart\Database\Migrations\CreateCartTables;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Modules\Checkout\Database\Migrations\CreateCheckoutSessions;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * STOREFRONT FM-ST-02 (P1): the product detail page is the buyer's
 * purchase entry point.
 *
 * Lanes:
 *   - the published detail page carries ONE CSRF-protected add-to-cart
 *     form (action /cart/items) submitting identifiers + quantity only:
 *     hidden product_slug, radio license_option_id (default pre-checked,
 *     unpriced options disabled), number quantity — the price column is
 *     display-only server-rendered text and NO price input exists;
 *   - a guest submission hits the session filter's login redirect and
 *     never lands a row;
 *   - a buyer submission through the exact form payload lands the cart
 *     row and the cart page shows the server-resolved price/subtotal
 *     (the CartAccessTest lane carried to the detail surface);
 *   - a FOREIGN license option (scoped to another product) is refused
 *     server-side — AddItemToCart's scoping validation, no row created;
 *   - quantity bounds are enforced server-side (0 and 100 refused);
 *   - the buyer journey continues: detail form → cart row → checkout
 *     initiation (POST /checkout/sessions redirects to the session
 *     landing page, which renders).
 *
 * Staging mirrors CartAccessTest (all discoverable migrations once;
 * explicit catalog/cart/checkout table guards) — the SQLite feature
 * lane; CacheAside is disabled under the testing environment, so every
 * read re-queries the staged rows.
 *
 * @covers CHK-001 CHK-002 CAT-007
 */
final class ProductDetailPurchaseTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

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
        if (! \Tests\Support\Table::exists('checkout_sessions')) {
            (new CreateCheckoutSessions())->up();
        }
    }

    protected function tearDown(): void
    {
        if (\Tests\Support\Table::exists('cart_items')) {
            \Tests\Support\Table::clear('cart_items');
            \Tests\Support\Table::clear('carts');
        }
        if (\Tests\Support\Table::exists('checkout_sessions')) {
            \Tests\Support\Table::clear('checkout_sessions');
        }
        if (\Tests\Support\Table::exists('outbox_events')) {
            \Tests\Support\Table::clear('outbox_events');
        }

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // The form (FM-ST-02 acceptance)
    // ----------------------------------------------------------------

    public function testDetailShowsTheCsrfProtectedAddToCartForm(): void
    {
        [, $optionId] = $this->stagePublishedProduct('detail-form-a', 4900);

        $result = $this->get('catalog/products/detail-form-a');

        $result->assertOK();

        // ONE form posting identifiers + quantity to the cart route; the
        // CSRF hidden field rides along (Security::$tokenRandomize=false
        // — the session-stable hash).
        $result->assertSeeElement('form[action=/cart/items]');
        $result->assertSeeElement('input[name=product_slug]');
        $result->assertSeeElement('input[value=detail-form-a]');
        $result->assertSeeElement('input[name=' . csrf_token() . ']');

        // The default license option is pre-selected; quantity + submit
        // controls exist.
        $body = (string) $result->getBody();
        self::assertMatchesRegularExpression(
            '/name="license_option_id"[^>]*value="' . $optionId . '"[^>]*checked/s',
            $body,
            'The default license option radio is checked.',
        );
        $result->assertSeeElement('input[name=quantity]');
        $result->assertSeeElement('button[type=submit]');
        self::assertMatchesRegularExpression('/name="quantity"[^>]*min="1"/s', $body);
        self::assertMatchesRegularExpression('/name="quantity"[^>]*max="99"/s', $body);
        self::assertMatchesRegularExpression('/form[^>]*method="post"[^>]*action="\/cart\/items"/s', $body);

        // The price is display-only server-rendered text (CHK-002 — no
        // client-supplied price is ever submitted).
        $result->assertSee('49.00 USD');
        self::assertDoesNotMatchRegularExpression(
            '/<input[^>]*name="price/i',
            $body,
            'No price input exists anywhere on the detail surface.',
        );
    }

    public function testUnpricedOptionsRenderDisabledAndUnsubmittable(): void
    {
        [, $optionId] = $this->stageUnpricedProduct('detail-unpriced');

        $result = $this->get('catalog/products/detail-unpriced');

        $result->assertOK();

        $body = (string) $result->getBody();

        // No price resolves server-side → the option radio is disabled
        // (never submittable) and nothing is pre-selected.
        self::assertMatchesRegularExpression(
            '/name="license_option_id"[^>]*value="' . $optionId . '"[^>]*disabled/s',
            $body,
            'An unpriced option renders a disabled radio.',
        );
        self::assertDoesNotMatchRegularExpression(
            '/name="license_option_id"[^>]*checked/s',
            $body,
            'Nothing is pre-selected when no option is purchasable.',
        );
        $result->assertSee('To be configured');
    }

    // ----------------------------------------------------------------
    // Submission behavior (the unchanged server-side validation chain)
    // ----------------------------------------------------------------

    public function testGuestFormSubmissionRedirectsToLoginWithoutACartRow(): void
    {
        [, $optionId] = $this->stagePublishedProduct('detail-guest', 4900);

        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'detail-guest',
            'license_option_id' => $optionId,
            'quantity'          => 1,
        ]))->assertRedirect();

        self::assertSame(0, $this->cartItemCount());
    }

    public function testBuyerAddsToCartThroughTheDetailForm(): void
    {
        $userId = $this->loginAs('buyer');

        [, $optionId] = $this->stagePublishedProduct('detail-buy-a', 4900);

        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'detail-buy-a',
            'license_option_id' => $optionId,
            'quantity'          => 2,
        ]))->assertRedirect();

        // The cart row landed with the submitted quantity.
        $row = db()->table('cart_items')
            ->select('quantity')
            ->join('carts', 'carts.id = cart_items.cart_id', 'INNER')
            ->where('carts.user_id', $userId)
            ->limit(1)
            ->get()
            ->getRowArray();

        self::assertNotNull($row, 'The detail form submission landed a cart row.');
        self::assertSame(2, (int) $row['quantity']);

        // CHK-002: unit price + subtotal are resolved server-side at read
        // time (49.00 USD per unit; 2 × 49.00 = 98.00 USD subtotal).
        $cart = $this->get('cart');
        $cart->assertOK();
        $cart->assertSee('detail-buy-a Display');
        $cart->assertSee('49.00 USD');
        $cart->assertSee('98.00 USD');
    }

    public function testForeignLicenseOptionIsRefusedServerSide(): void
    {
        $this->loginAs('buyer');

        [, $ownOption]     = $this->stagePublishedProduct('detail-foreign-a', 4900);
        [, $foreignOption] = $this->stagePublishedProduct('detail-foreign-b', 4900);

        // product_slug of A + license option of B: the option is scoped to
        // a DIFFERENT product — AddItemToCart refuses it (no
        // option-existence oracle, no row).
        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'detail-foreign-a',
            'license_option_id' => $foreignOption,
            'quantity'          => 1,
        ]))->assertRedirect();

        self::assertSame(0, $this->cartItemCount(), 'A foreign option id never lands a cart row.');
    }

    public function testQuantityBoundsAreEnforcedServerSide(): void
    {
        $this->loginAs('buyer');

        [, $optionId] = $this->stagePublishedProduct('detail-bounds', 4900);

        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'detail-bounds',
            'license_option_id' => $optionId,
            'quantity'          => 0,
        ]))->assertRedirect();

        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'detail-bounds',
            'license_option_id' => $optionId,
            'quantity'          => 100, // CartRules::QUANTITY_MAX is 99
        ]))->assertRedirect();

        self::assertSame(0, $this->cartItemCount(), 'Out-of-bounds quantities never land rows.');
    }

    // ----------------------------------------------------------------
    // Journey continuation: detail form → cart row → checkout initiation
    // ----------------------------------------------------------------

    public function testBuyerJourneyContinuesFromTheDetailFormToCheckoutInitiation(): void
    {
        $this->loginAs('buyer');

        [, $optionId] = $this->stagePublishedProduct('detail-journey', 4900);

        // Step 1: the detail form payload lands the cart row.
        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'detail-journey',
            'license_option_id' => $optionId,
            'quantity'          => 1,
        ]))->assertRedirect();

        self::assertSame(1, $this->cartItemCount());

        // Step 2: checkout initiation freezes the cart into a session.
        $start = $this->post('checkout/sessions', $this->withCsrf([]));

        $start->assertRedirect();

        $redirectUrl = (string) $start->getRedirectUrl();
        self::assertStringContainsString('/checkout/CO-', $redirectUrl, 'Initiation routes to the checkout session landing page.');

        // Step 3: the landing page renders for the buyer.
        $sessionRef = basename(parse_url($redirectUrl, PHP_URL_PATH));
        $landing = $this->get('checkout/' . $sessionRef);
        $landing->assertOK();
        $landing->assertSee('detail-journey Display');
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * CSRF token for POSTing through the global csrf filter
     * (CartAccessTest pattern; tokenRandomize=false, regenerate=true —
     * hash read fresh per request).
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
     *       this file (CartAccessTest pattern).
     */
    private function loginAs(string $group): int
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

        helper('auth'); // Shield's auth() helper (no-op-safe if absent)
        auth()->login($user);

        return $userId;
    }

    /**
     * Stage one published, priced product with a default active option
     * (unique slug per call; CartAccessTest pattern).
     *
     * @return list{int, int} [productId, optionId]
     */
    private function stagePublishedProduct(string $slug, int $priceMinor): array
    {
        $familyId  = CatalogTestDatabase::family(sprintf('%s Family', $slug));
        $productId = CatalogTestDatabase::product(7, $familyId, $slug, 'published', [
            'price_amount_minor' => $priceMinor,
            'currency'           => 'USD',
        ]);

        $optionId = CatalogTestDatabase::licenseOption($productId, 21, ['is_default' => 1]);

        return [$productId, $optionId];
    }

    /**
     * Stage one published product with NO price plus its unpriced default
     * option (price_override null — nothing resolves a price
     * server-side; the option must render disabled).
     *
     * @return list{int, int} [productId, optionId]
     */
    private function stageUnpricedProduct(string $slug): array
    {
        $familyId  = CatalogTestDatabase::family(sprintf('%s Family', $slug));
        $productId = CatalogTestDatabase::product(7, $familyId, $slug, 'published');

        $optionId = CatalogTestDatabase::licenseOption($productId, 21, ['is_default' => 1]);

        return [$productId, $optionId];
    }

    /** Cart item row count for ANY user's cart (guest lanes: zero). */
    private function cartItemCount(): int
    {
        return (int) db()->table('cart_items')
            ->join('carts', 'carts.id = cart_items.cart_id', 'INNER')
            ->countAllResults();
    }
}
