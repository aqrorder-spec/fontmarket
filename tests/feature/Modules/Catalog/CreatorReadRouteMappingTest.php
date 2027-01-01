<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Catalog;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\Catalog\Application\Queries\ProductPricingQuery;
use Modules\Catalog\Infrastructure\DatabaseProvider;
use Tests\Support\Catalog\CatalogTestDatabase;
use Tests\Support\Checkout\StubProductPricingQuery;
use Tests\Support\TestCase;
use Tests\Support\Table;

/**
 * PM-RIDER-03 (PM3-COV-01 b/d, 2027-01-01): the creator read routes'
 * mapping lanes — the COV-01 evidence gap the per-module series carried
 * forward ("Carried forward: (b) the creator/admin HTTP-mapping lanes";
 * the admin half is covered by AdminMutationGateTest, recorded there —
 * this file is the creator half plus the promised pricing parity lane).
 *
 *   - the three session-only read surfaces answer a GUEST with the
 *     login redirect (never the form, never an error);
 *   - the edit surface answers a logged-in creator asking for a
 *     foreign/unknown id with the not-found flash + redirect (IDOR-safe
 *     read mapping over HTTP, previously exercised only through the
 *     query's unit lane);
 *   - the pricing parity lane: the REAL ProductPricingQuery and the
 *     Checkout tests' StubProductPricingQuery answer identically over
 *     the same staged facts (the fake-vs-real parity PM-AUD-03 :39
 *     promised — the stub is the confirm-time re-pricing source in
 *     every Checkout unit lane).
 *
 * @covers PM3-COV-01
 */
final class CreatorReadRouteMappingTest extends TestCase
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

        if (! Table::exists('products')) {
            CatalogTestDatabase::stage([]);
        }
    }

    protected function tearDown(): void
    {
        Table::truncateMaster();

        parent::tearDown();
    }

    public function testAGuestOnTheCreatorProductsIndexRedirectsToLogin(): void
    {
        $result = $this->get('creator/products');

        $result->assertRedirect();
        self::assertStringContainsString('/login', $result->response()->getHeader('Location')->getValue());
    }

    public function testAGuestOnTheNewProductFormRedirectsToLogin(): void
    {
        $result = $this->get('creator/products/new');

        $result->assertRedirect();
        self::assertStringContainsString('/login', $result->response()->getHeader('Location')->getValue());
    }

    public function testAGuestOnTheEditFormRedirectsToLogin(): void
    {
        $result = $this->get('creator/products/1/edit');

        $result->assertRedirect();
        self::assertStringContainsString('/login', $result->response()->getHeader('Location')->getValue());
    }

    public function testAForeignProductIdAnswersTheNotFoundFlashAndRedirect(): void
    {
        $creatorId = $this->loginAs('creator');
        CatalogTestDatabase::stage([$creatorId, 991]);

        $foreignProductId = CatalogTestDatabase::product(
            991,
            CatalogTestDatabase::family('Foreign Owner Family'),
            'foreign-owned-lane',
            'draft',
        );

        $result = $this->get('creator/products/' . $foreignProductId . '/edit');

        $result->assertRedirect();

        $error = (string) (session()->getFlashdata('creatorProductsError') ?? '');

        self::assertStringContainsString('Product not found', $error, 'The foreign id answers the not-found flash.');

        self::assertStringNotContainsString(
            'foreign-owned-lane',
            (string) $result->response()->getBody(),
            'The foreign product\'s data never reaches the response body.',
        );
    }

    public function testAnUnknownProductIdAnswersTheNotFoundFlashAndRedirect(): void
    {
        $this->loginAs('creator');

        $result = $this->get('creator/products/999999/edit');

        $result->assertRedirect();

        $error = (string) (session()->getFlashdata('creatorProductsError') ?? '');

        self::assertStringContainsString('Product not found', $error, 'The unknown id answers the not-found flash.');
    }

    /**
     * PM3-COV-01 (d) — the parity lane: real query and Checkout stub over
     * the same staged facts answer identical summaries (id, template,
     * name, price override, currency, default/active), for both the
     * active-list and the single-option reads.
     */
    public function testTheRealPricingQueryAndTheCheckoutStubAnswerIdentically(): void
    {
        $creatorId = 341;
        CatalogTestDatabase::stage([$creatorId]);
        CatalogTestDatabase::licenseTemplate(21, ['name' => 'Desktop License']);

        $productId = CatalogTestDatabase::product(
            $creatorId,
            CatalogTestDatabase::family('Parity Family'),
            'parity-lane',
            'published',
            ['price_amount_minor' => 4900, 'currency' => 'USD'],
        );

        $optionId = CatalogTestDatabase::licenseOption($productId, 21, [
            'price_override' => 3900,
            'is_default'     => 1,
            'is_active'      => 1,
        ]);

        // The same facts, scripted into the Checkout test double.
        $stub = new StubProductPricingQuery([
            $productId => [
                StubProductPricingQuery::option($productId, [
                    'id'          => $optionId,
                    'templateId'  => 21,
                    'name'        => 'Desktop License',
                    'priceOverride' => 3900,
                    'currency'    => 'USD',
                    'isDefault'   => true,
                    'isActive'    => true,
                ]),
            ],
        ]);

        $real = new ProductPricingQuery(
            DatabaseProvider::productLicenseOptionRepository(),
            DatabaseProvider::productRepository(),
        );

        $realList = $real->activeOptionsForProduct($productId);
        $stubList = $stub->activeOptionsForProduct($productId);

        self::assertCount(1, $realList);
        self::assertCount(1, $stubList);
        self::assertSame($realList[0]->toArray(), $stubList[0]->toArray(), 'PM3-COV-01 (d): the active-list answers are identical on the same facts.');

        $realOne = $real->findActiveOption($productId, $optionId);
        $stubOne = $stub->findActiveOption($productId, $optionId);

        self::assertNotNull($realOne);
        self::assertNotNull($stubOne);
        self::assertSame($realOne->toArray(), $stubOne->toArray(), 'The single-option answers are identical on the same facts.');

        self::assertNull($real->findActiveOption($productId, $optionId + 1), 'The real query answers null for an unknown option.');
        self::assertNull($stub->findActiveOption($productId, $optionId + 1), 'The stub answers null for an unknown option — the parity holds on the refusal too.');
    }

    // ----------------------------------------------------------------

    private function loginAs(string $group): int
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);

        $user = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => $group . '_' . $suffix,
            'email'    => $group . '_' . $suffix . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        $user = $users->findById($users->getInsertID());
        $user->addGroup($group);

        $this->loginShieldUser($user);

        return (int) $user->id;
    }
}
