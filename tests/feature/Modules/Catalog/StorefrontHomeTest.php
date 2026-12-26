<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\TestCase;

/**
 * STOREFRONT FM-ST-01 (P1): the storefront root is the actual marketplace
 * surface, not the stock framework welcome page.
 *
 * Lanes:
 *   - GET / renders the published-products storefront listing (the same
 *     PublicCatalogController::index surface served at /catalog/products)
 *     and NO framework welcome content;
 *   - the root lists PUBLISHED products only (CAT-007 posture inherited);
 *   - guest state is correct (Sign in, never the logged-in control set);
 *   - the acceptance link set (catalog, search, collections, account,
 *     cart) is present and every target RESOLVES — public surfaces 200,
 *     session-gated surfaces redirect to login, never 404;
 *   - the canonical /catalog/products listing remains served unchanged.
 *
 * @covers CAT-007
 */
final class StorefrontHomeTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * @var string|list<string>
     */
    protected $namespace = 'Modules\Catalog';

    private const CREATOR = 7;

    protected function setUp(): void
    {
        parent::setUp();

        CatalogTestDatabase::stage([self::CREATOR]);
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    private function publishedProduct(string $slug, string $familyName): void
    {
        $familyId = CatalogTestDatabase::family($familyName);

        CatalogTestDatabase::product(self::CREATOR, $familyId, $slug, 'published', [
            'price_amount_minor' => 4900,
            'currency'           => 'USD',
        ]);
    }

    public function testRootRendersTheStorefrontListingNotTheFrameworkWelcomePage(): void
    {
        $this->publishedProduct('root-landing', 'Root Landing Family');

        $result = $this->get('/');

        $result->assertOK();
        $result->assertSee('Browse font families');
        $result->assertSee('root-landing Display');
        $result->assertSee('Root Landing Family');
        $result->assertDontSee('Welcome to CodeIgniter');
    }

    public function testRootListsPublishedProductsOnly(): void
    {
        $this->publishedProduct('root-published', 'Root Published Family');

        $familyId = CatalogTestDatabase::family('Root Draft Family');
        CatalogTestDatabase::product(self::CREATOR, $familyId, 'root-draft', 'draft');

        $result = $this->get('/');

        $result->assertOK();
        $result->assertSee('root-published Display');
        $result->assertDontSee('root-draft Display');
    }

    public function testRootGuestStateShowsSignIn(): void
    {
        $result = $this->get('/');

        $result->assertOK();
        $result->assertSee('Sign in');
        $result->assertDontSee('Sign out');
    }

    public function testRootCarriesTheResolvingStorefrontLinkSet(): void
    {
        $result = $this->get('/');

        $result->assertOK();

        // The acceptance link set (catalog, search, collections, account,
        // cart) is present in the rendered storefront layout.
        $body = (string) $result->response()->getBody();
        self::assertStringContainsString('href="/catalog/products"', $body);
        self::assertStringContainsString('href="/catalog/collections"', $body);
        self::assertStringContainsString('href="/search"', $body);
        self::assertStringContainsString('href="/account/library"', $body);
        self::assertStringContainsString('href="/cart"', $body);

        // Every target resolves: public surfaces 200, session-gated
        // surfaces push to login — never a 404 (the acceptance set).
        $this->get('catalog/products')->assertOK();
        $this->get('catalog/collections')->assertOK();
        $this->get('search')->assertOK();

        $account = $this->get('account/library');
        $account->assertRedirect();

        $cart = $this->get('cart');
        $cart->assertRedirect();
    }

    public function testCanonicalCatalogListingRemainsServed(): void
    {
        $this->publishedProduct('root-canonical', 'Root Canonical Family');

        $result = $this->get('catalog/products');

        $result->assertOK();
        $result->assertSee('Browse font families');
        $result->assertSee('root-canonical Display');
    }
}
