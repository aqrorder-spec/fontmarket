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
        $response->assertSee('File downloads land with the delivery module', false);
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

        auth()->login($user);

        return (int) $users->getInsertID();
    }

    /**
     * Seed an orders/order_items/license_snapshots/entitlements chain owned
     * by $buyerId and return the entitlement id (row inserts; FK-satisfied
     * against the stand-ins below).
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
            'product_id'         => 201,
            'product_slug'       => 'product-201',
            'product_display_name' => 'Product 201',
            'creator_id'         => 3,
            'creator_display_name' => 'Fixture Creator',
            'license_option_id'  => 11,
            'license_snapshot'   => json_encode([
                'template_id'      => 1,
                'name'             => 'Desktop Commercial',
                'description'      => 'Fixture license terms.',
                'template_version' => 'v1',
                'usage_limits'     => [['kind' => 'desktop', 'limit' => 5]],
            ]),
            'asset_version_id'   => 41,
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
            'license_option_id'  => 11,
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
            'product_id'         => 201,
            'asset_version_id'   => 41,
            'license_snapshot_id' => $snapshotId,
            'status'             => 'active',
            'created_at'         => '2026-12-18 12:10:00',
            'updated_at'         => '2026-12-18 12:10:00',
        ]);

        return (int) db()->insertID();
    }

    /**
     * FK-target stand-ins for the part-3 migration (Asset-module migration
     * test pattern): users comes from Shield's own migrations; the rest are
     * owned by other modules and get minimal shapes here.
     */
    private function ensurePartThreeDependencies(): void
    {
        $forge = \Config\Database::forge();

        if (! \Tests\Support\Table::exists('products')) {
            $forge->addField([
                'id'   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'slug' => ['type' => 'VARCHAR', 'constraint' => 191],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('products', true);

            db()->table('products')->insert(['id' => 201, 'slug' => 'product-201']);
        }

        if (! \Tests\Support\Table::exists('asset_versions')) {
            $forge->addField([
                'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('asset_versions', true);

            db()->table('asset_versions')->insert(['id' => 41]);
        }

        if (! \Tests\Support\Table::exists('license_templates')) {
            $forge->addField([
                'id'   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'name' => ['type' => 'VARCHAR', 'constraint' => 191],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('license_templates', true);

            db()->table('license_templates')->insert(['id' => 1, 'name' => 'Desktop Commercial']);
        }

        if (! \Tests\Support\Table::exists('product_license_options')) {
            $forge->addField([
                'id'                 => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'product_id'         => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
                'license_template_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('product_license_options', true);

            db()->table('product_license_options')->insert(['id' => 11, 'product_id' => 201, 'license_template_id' => 1]);
        }

        if (! \Tests\Support\Table::exists('orders')) {
            $forge->addField([
                'id'             => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'order_number'   => ['type' => 'VARCHAR', 'constraint' => 50],
                'buyer_id'       => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
                'status'         => ['type' => 'VARCHAR', 'constraint' => 32],
                'currency'       => ['type' => 'CHAR', 'constraint' => 3],
                'subtotal_minor' => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'discount_minor' => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'fee_minor'      => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'tax_minor'      => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'total_minor'    => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'idempotency_key' => ['type' => 'VARCHAR', 'constraint' => 191],
                'placed_at'      => ['type' => 'DATETIME', 'null' => true],
                'paid_at'        => ['type' => 'DATETIME', 'null' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('orders', true);
        }

        if (! \Tests\Support\Table::exists('order_items')) {
            $forge->addField([
                'id'                 => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'order_id'           => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
                'product_id'         => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
                'product_slug'       => ['type' => 'VARCHAR', 'constraint' => 191],
                'product_display_name' => ['type' => 'VARCHAR', 'constraint' => 191],
                'creator_id'         => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
                'creator_display_name' => ['type' => 'VARCHAR', 'constraint' => 191],
                'license_option_id'  => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
                'license_snapshot'   => ['type' => 'TEXT'],
                'asset_version_id'   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'null' => true],
                'unit_price_minor'   => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'discount_minor'     => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'fee_minor'          => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'total_minor'        => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
                'quantity'           => ['type' => 'INT', 'constraint' => 10, 'unsigned' => true],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('order_items', true);
        }
    }
}
