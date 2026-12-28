<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Analytics;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Cart\Database\Migrations\CreateCartTables;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Modules\Checkout\Database\Migrations\CreateCheckoutSessions;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Table;
use Tests\Support\TestCase;

/**
 * PM4-REM-01 (PM-AUD-04 finding PM4-COV-01 b, 2026-12-28): two of the three
 * PRD §6.12 minimum events with NO emission test anywhere — the §6.12
 * coverage gate (MinimumEventCoverageTest) is a str_contains over module
 * sources, so `catalog.product_viewed` and `cart.item_added` were only
 * ever SPELLED, never proven on a journey (the third, order.fulfilled, has
 * its own unit lane). Both lanes drive the real storefront HTTP path and
 * assert the analytics row — the test the PM-AUD-04 taxonomy map showed
 * missing (0 of the 4 direct-recorded names had a row-level lane beyond
 * specimen_interacted and download_failed).
 *
 * Staging mirrors ProductDetailPurchaseTest (the SQLite feature lane;
 * CacheAside is disabled under the testing environment).
 *
 * @covers PM4-COV-01
 */
final class MinimumEventEmissionHttpTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Table::exists('users')) {
            CatalogTestDatabase::ensureUsersTable(); // stand-in if discovery did not run
        }
        if (! Table::exists('license_templates')) {
            CatalogTestDatabase::ensureLicenseTemplates();
        }
        if (! Table::exists('products')) {
            (new CreateCatalogTables())->up();
            CatalogTestDatabase::ensureProductLicenseOptions();
        }

        CatalogTestDatabase::licenseTemplate(21);

        if (! Table::exists('carts')) {
            (new CreateCartTables())->up();
        }
        if (! Table::exists('checkout_sessions')) {
            (new CreateCheckoutSessions())->up();
        }

        Table::clear('analytics_events');
    }

    protected function tearDown(): void
    {
        if (Table::exists('cart_items')) {
            Table::clear('cart_items');
            Table::clear('carts');
        }
        if (Table::exists('checkout_sessions')) {
            Table::clear('checkout_sessions');
        }
        if (Table::exists('outbox_events')) {
            Table::clear('outbox_events');
        }
        Table::clear('analytics_events');

        parent::tearDown();
    }

    public function testAProductDetailViewRecordsCatalogProductViewed(): void
    {
        [$productId] = $this->stagePublishedProduct('emit-viewed', 4900);

        $this->get('catalog/products/emit-viewed')->assertOK();

        $rows = db()->table('analytics_events')->where('event_name', 'catalog.product_viewed')->get()->getResultArray();

        self::assertCount(1, $rows, 'One detail view, one catalog.product_viewed row.');
        self::assertNull($rows[0]['actor_id'], 'A guest records a null actor id.');

        $payload = json_decode((string) $rows[0]['payload'], true);

        self::assertSame($productId, $payload['product_id']);
        self::assertSame('emit-viewed', $payload['slug']);
    }

    public function testALoggedInViewCarriesTheBuyerIdAsTheActor(): void
    {
        $this->stagePublishedProduct('emit-viewed-buyer', 4900);

        $userId = $this->loginAs('buyer');

        $this->get('catalog/products/emit-viewed-buyer')->assertOK();

        $row = db()->table('analytics_events')->where('event_name', 'catalog.product_viewed')->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame($userId, (int) $row['actor_id'], 'A logged-in buyer records their user id.');
    }

    public function testAnAddToCartRecordsCartItemAdded(): void
    {
        $userId = $this->loginAs('buyer');

        [$productId, $optionId] = $this->stagePublishedProduct('emit-cart', 4900);

        $this->post('cart/items', $this->withCsrf([
            'product_slug'       => 'emit-cart',
            'license_option_id' => $optionId,
            'quantity'          => 2,
        ]))->assertRedirect();

        $rows = db()->table('analytics_events')->where('event_name', 'cart.item_added')->get()->getResultArray();

        self::assertCount(1, $rows, 'One add-to-cart, one cart.item_added row.');

        $payload = json_decode((string) $rows[0]['payload'], true);

        self::assertSame($productId, $payload['product_id']);
        self::assertSame($optionId, $payload['license_option_id']);
        self::assertSame(2, $payload['quantity']);
        self::assertSame($userId, (int) $rows[0]['actor_id']);
    }

    /**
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
     * Shield 1.2 public API — UserModel::save, User::addGroup, auth()->login
     * (the ProductDetailPurchaseTest / CartAccessTest pattern).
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

        helper('auth');
        auth()->login($user);

        return $userId;
    }

    /**
     * One published, priced product with a default active option.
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
}
