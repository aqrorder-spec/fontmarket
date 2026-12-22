<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\License;

use CodeIgniter\Test\DatabaseTestTrait;
use CodeIgniter\Test\FeatureTestTrait;
use Modules\License\Database\Migrations\CreateLicenseSnapshotsEntitlements;
use Tests\Support\TestCase;

/**
 * HTTP behavior of the buyer purchase library (LIC-004/006; feature lane):
 * session gating, buyer-scoped visibility (IDOR negative: another buyer's
 * library detail renders 404, never the row), and the receipt surface
 * with its verification hash block.
 *
 * Shield API usage (UserModel/User entity/addGroup/login) follows the
 * documented Shield 1.2 public API — NEEDS_REVIEW at the owner install
 * gate per ADR-0014 (vendor not present in the authoring environment;
 * same helper posture as LicenseTemplatesAdminAuthzTest).
 *
 * @covers LIC-004 LIC-006
 */
final class LibraryAccessTest extends TestCase
{
    use FeatureTestTrait;
    use DatabaseTestTrait;

    /**
     * Run all discoverable migrations once (Shield users/groups tables for
     * login) but never regress between tests. The part-3 migration runs
     * explicitly below with FK-target stand-ins (module migration
     * discovery is an aggregator concern).
     */
    protected $migrate     = true;
    protected $migrateOnce = true;
    protected $refresh     = false;
    protected $namespace   = null;

    private ?CreateLicenseSnapshotsEntitlements $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensurePartThreeDependencies();

        // Guarded: the once-migration already created the part-3 tables for
        // the first test; the unguarded up() collided with them.
        $this->migration = new CreateLicenseSnapshotsEntitlements();

        if (! \Tests\Support\Table::exists('entitlements')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only, FK-safe child-first. Dropping the tables here starved
        // every later lane (557 tests hit "no such table: db_entitlements").
        \Tests\Support\Table::clear('entitlements');
        \Tests\Support\Table::clear('license_snapshots');

        parent::tearDown();
    }

    public function testGuestLibraryIsRedirectedToLogin(): void
    {
        $this->get('account/library')->assertRedirect();
    }

    public function testGuestDetailIsRedirectedToLogin(): void
    {
        $this->get('account/library/1')->assertRedirect();
    }

    public function testGuestReceiptIsRedirectedToLogin(): void
    {
        $this->get('account/library/1/receipt')->assertRedirect();
    }

    public function testBuyerSeesOwnLibraryRows(): void
    {
        $buyerId = $this->loginAs('buyer');
        $entitlementId = $this->seedEntitlementFor($buyerId);

        $response = $this->get('account/library');
        $response->assertStatus(200);
        $response->assertSee('Product 201');
        $response->assertSee('FM-2026-0001');
        $response->assertSee('Active');
    }

    public function testBuyerDetailRendersFrozenLicenseTerms(): void
    {
        $buyerId = $this->loginAs('buyer');
        $entitlementId = $this->seedEntitlementFor($buyerId);

        $response = $this->get('account/library/' . $entitlementId);
        $response->assertStatus(200);
        $response->assertSee('Desktop Commercial');
        $response->assertSee('Usage limits');
        $response->assertSee('File downloads land with the delivery module');
    }

    public function testBuyerReceiptCarriesVerificationHash(): void
    {
        $buyerId = $this->loginAs('buyer');
        $entitlementId = $this->seedEntitlementFor($buyerId);

        $expectedHash = hash('sha256', implode('|', ['FM-2026-0001', (string) $entitlementId, 'v1', '1250000']));

        $response = $this->get('account/library/' . $entitlementId . '/receipt');
        $response->assertStatus(200);
        $response->assertSee('License receipt');
        $response->assertSee('Verification');
        $response->assertSee($expectedHash);
    }

    public function testOtherBuyerDetailRenders404(): void
    {
        $ownerId = $this->loginAs('buyer');
        $entitlementId = $this->seedEntitlementFor($ownerId);

        // Buyer B (a different account) must NOT see the owner's library.
        $otherId = $this->loginAs('buyer');
        $this->assertNotSame($ownerId, $otherId, 'Fixture guard: two distinct buyer accounts.');

        $this->get('account/library/' . $entitlementId)->assertStatus(404);
    }

    public function testOtherBuyerReceiptRenders404(): void
    {
        $ownerId = $this->loginAs('buyer');
        $entitlementId = $this->seedEntitlementFor($ownerId);

        $this->loginAs('buyer');

        $this->get('account/library/' . $entitlementId . '/receipt')->assertStatus(404);
    }

    public function testUnknownEntitlementDetailRenders404(): void
    {
        $this->loginAs('buyer');

        $this->get('account/library/999999')->assertStatus(404);
    }

    /**
     * Renderer-data pollution regression (session-18): CI4's shared View
     * persists data across render() calls while Config\View::$saveData is
     * true, and FeatureTestTrait resets request/filters/validation per
     * simulated request but NOT the renderer. The 404 lanes above render
     * the library index view with notFound=true; without the per-test
     * renderer reset in Tests\Support\TestCase::setUp() that flag SURVIVED
     * into this lane's listing render (the not-found branch replaced the
     * row table) whenever the suite ran in ONE phpunit process — observed
     * as the Security-suite re-execution of this class failing on
     * testBuyerSeesOwnLibraryRows when `vendor/bin/phpunit` ran both
     * testsuites. Declaration order matters: this lane MUST stay AFTER the
     * 404 lanes so a plain class-only run reproduces the pollution chain.
     */
    public function testBuyerListingAfterEarlierNotFoundRendersTheRow(): void
    {
        $buyerId = $this->loginAs('buyer');
        $this->seedEntitlementFor($buyerId);

        $response = $this->get('account/library');
        $response->assertStatus(200);
        $response->assertSee('Product 201');
        $response->assertSee('FM-2026-0001');
        $response->assertSee('Active');
        $response->assertDontSee('That license was not found in your library.');
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * @todo NEEDS_REVIEW (ADR-0014): Shield 1.2 public API — UserModel::save,
     *       User::addGroup, auth()->login. Verify against the installed
     *       vendor at the owner gate; fixes are mechanical and local to
     *       this file (same posture as LicenseTemplatesAdminAuthzTest).
     */
    private function loginAs(string $group): int
    {
        $suffix = bin2hex(random_bytes(4));

        helper('auth'); // Shield's auth() helper (no-op-safe if absent)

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

        return (int) $users->getInsertID();
    }

    /** FK-parent rows staged by ensurePartThreeDependencies(). */
    private int $fixtureProduct = 0;

    private int $fixtureOption = 0;

    private int $fixtureAssetVersion = 0;

    /**
     * Seed an orders/order_items/license_snapshots/entitlements chain owned
     * by $buyerId and return the entitlement id (row inserts; FK-satisfied
     * against the staged parent rows above).
     */
    private function seedEntitlementFor(int $buyerId): int
    {
        db()->table('orders')->insert([
            'order_number'    => 'FM-2026-0001',
            'buyer_id'       => $buyerId,
            'status'         => 'fulfilled',
            'currency'       => 'USD',
            'subtotal_minor' => 1250000,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 1250000,
            'idempotency_key' => 'feature-' . $buyerId,
            'placed_at'      => '2026-12-18 12:00:00',
            'paid_at'        => '2026-12-18 12:05:00',
            'created_at'     => '2026-12-18 12:00:00',
            'updated_at'     => '2026-12-18 12:00:00',
        ]);

        $orderId = (int) db()->insertID();

        db()->table('order_items')->insert([
            'order_id'           => $orderId,
            'product_id'         => $this->fixtureProduct,
            'product_slug'       => 'product-201',
            'product_display_name' => 'Product 201',
            'creator_id'         => 3,
            'creator_display_name' => 'Fixture Creator',
            'license_option_id'  => $this->fixtureOption,
            'license_snapshot'   => json_encode([
                'template_id'      => 1,
                'name'             => 'Desktop Commercial',
                'description'      => 'Fixture license terms.',
                'template_version' => 'v1',
                'usage_limits'     => [['kind' => 'desktop', 'limit' => 5]],
            ]),
            'asset_version_id'   => $this->fixtureAssetVersion,
            'unit_price_minor'   => 1250000,
            'discount_minor'     => 0,
            'fee_minor'          => 0,
            'total_minor'        => 1250000,
            'quantity'           => 1,
            'created_at'         => '2026-12-18 12:00:00',
        ]);

        $orderItemId = (int) db()->insertID();

        $snapshotId = (int) db()->table('license_snapshots')->insert([
            'order_item_id'      => $orderItemId,
            'license_option_id'  => $this->fixtureOption,
            'license_template_id' => 1,
            'terms_snapshot'     => json_encode([
                'template_id'      => 1,
                'name'             => 'Desktop Commercial',
                'description'      => 'Fixture license terms.',
                'template_version' => 'v1',
                'usage_limits'     => [['kind' => 'desktop', 'limit' => 5]],
            ]),
            'currency'           => 'USD',
            'price_minor'        => 1250000,
            'template_version'   => 'v1',
            'created_at'         => '2026-12-18 12:00:00',
        ]);

        db()->table('entitlements')->insert([
            'buyer_id'           => $buyerId,
            'order_id'           => $orderId,
            'order_item_id'      => $orderItemId,
            'product_id'         => $this->fixtureProduct,
            'asset_version_id'   => $this->fixtureAssetVersion,
            'license_snapshot_id' => $snapshotId,
            'status'             => 'active',
            'created_at'         => '2026-12-18 12:10:00',
            'updated_at'         => '2026-12-18 12:10:00',
        ]);

        return (int) db()->insertID();
    }

    /**
     * FK-parent row staging for the entitlement chain (seedEntitlementFor):
     * the once-migration creates every REAL module table, so the legacy
     * forge-stand-ins never ran — but the ROWS (user 3, product, license
     * option, asset version) are still required now the lane enforces FKs
     * (PRAGMA foreign_keys = ON). Stages idempotently via the shared
     * Catalog/Delivery fixture helpers and caches the resolved ids.
     */
    private function ensurePartThreeDependencies(): void
    {
        // fixture creator (order_items.creator_id FK)
        if (db()->table('users')->select('id')->where('id', 3)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert(['id' => 3, 'email' => 'fixture-creator@example.test']);
        }

        $familyId  = \Tests\Support\Catalog\CatalogTestDatabase::family('Library Fixture Family');
        $productId = \Tests\Support\Catalog\CatalogTestDatabase::product(3, $familyId, 'product-201', 'published', ['display_name' => 'Product 201']);
        $templateId = \Tests\Support\Catalog\CatalogTestDatabase::licenseTemplate(1);
        $optionId  = \Tests\Support\Catalog\CatalogTestDatabase::licenseOption($productId, $templateId);
        $assetVersionId = \Tests\Support\Delivery\DeliveryTestDatabase::assetVersion(3);

        $this->fixtureProduct = $productId;
        $this->fixtureOption  = $optionId;
        $this->fixtureAssetVersion = $assetVersionId;
    }
}
