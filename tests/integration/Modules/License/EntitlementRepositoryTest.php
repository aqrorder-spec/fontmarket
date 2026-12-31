<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\License;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Common\Pagination\PageRequest;
use Common\State\InvalidTransitionException;
use Modules\License\Application\Commands\ChangeEntitlementStatus;
use Modules\License\Application\DTO\EntitlementDetail;
use Modules\License\Application\DTO\EntitlementSummary;
use Modules\License\Database\Migrations\CreateLicenseSnapshotsEntitlements;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\License\Domain\Enums\EntitlementStatus;
use Modules\License\Infrastructure\DatabaseProvider;
use Tests\Support\License\SpyAuditWriter;
use Tests\Support\License\SpyOutbox;
use Tests\Support\License\FixedClock;
use Tests\Support\TestCase;

/**
 * License part 3 migration + repository + query coverage (LIC-003..006;
 * integration lane per CONVENTIONS.md, SQLite tests group).
 *
 * The 0900 migration is executed directly with users/products/orders/
 * order_items/asset_versions/license_templates/product_license_options
 * stand-ins because those tables are owned by Shield/Catalog/Order/Asset
 * (same pattern as the Asset module's migration test). The orders/
 * order_items stand-ins carry the full projection the frozen
 * OrderWithItems contract names — RECONCILED against the Order module's
 * 0700 migration (same-wave sibling, now on disk): column names match the
 * real schema exactly.
 *
 * @covers LIC-003 LIC-004 LIC-005 LIC-006
 */
final class EntitlementRepositoryTest extends TestCase
{
    private ?CreateLicenseSnapshotsEntitlements $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureUsersStandIn();
        $this->ensureFixtureParents();
        $this->ensureProductsStandIn();
        $this->ensureAssetVersionsStandIn();
        $this->ensureLicenseTemplatesStandIn();
        $this->ensureProductLicenseOptionsStandIn();
        $this->ensureOrdersStandIn();
        $this->ensureOrderItemsStandIn();

        $this->migration = new CreateLicenseSnapshotsEntitlements();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('entitlements')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        // Rows only (Tests\Support\Table::truncateMaster()) — dropping the
        // tables here stranded every later lane (missing-table cascades).
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testBothPartThreeTablesAreCreatedWithExpectedColumns(): void
    {
        $this->assertTrue(\Tests\Support\Table::exists('license_snapshots'));
        $this->assertTrue(\Tests\Support\Table::exists('entitlements'));

        $snapshotColumns = array_column(db()->getFieldData('license_snapshots'), 'name');

        $this->assertEqualsCanonicalizing([
            'id', 'order_item_id', 'license_option_id', 'license_template_id',
            'terms_snapshot', 'currency', 'price_minor', 'template_version', 'created_at',
        ], $snapshotColumns);

        $entitlementColumns = array_column(db()->getFieldData('entitlements'), 'name');

        $this->assertEqualsCanonicalizing([
            'id', 'buyer_id', 'order_id', 'order_item_id', 'product_id', 'asset_version_id',
            'license_snapshot_id', 'status', 'status_reason', 'status_changed_at',
            'created_at', 'updated_at',
        ], $entitlementColumns);

        $this->assertNotContains('deleted_at', $entitlementColumns, 'No soft deletes: entitlement history persists (LIC-005).');
    }

    public function testDuplicateEntitlementForOneOrderItemIsRejected(): void
    {
        $this->insertOrderFixture(1, 'FM-2026-0001', 7, 'paid', 101, 201, 41);
        $this->insertEntitlementFixture(7, 1, 101, 201, 41, 'active');

        $violated = false;

        try {
            // Same order_item_id: invariant 6 must reject the double issue.
            $this->insertEntitlementFixture(7, 1, 101, 201, 41, 'active');
        } catch (DatabaseException) {
            $violated = true;
        }

        $this->assertTrue($violated, 'Duplicate entitlement per order_item_id must be rejected by the UNIQUE constraint.');
    }

    public function testPairInsertRoundTripReadsFrozenFacts(): void
    {
        $this->insertOrderFixture(1, 'FM-2026-0001', 7, 'paid', 101, 201, 41);
        $this->insertOrderFixture(2, 'FM-2026-0002', 7, 'paid', 102, 202, 42);

        $repository = DatabaseProvider::entitlementRepository();

        $snapshot = LicenseSnapshot::fromOrderItem(
            $this->orderItemRow(101, 201, 41),
            'USD',
        );

        $entitlementId = $repository->insertWithSnapshot(
            $snapshot,
            Entitlement::issue(buyerId: 7, orderId: 1, orderItemId: 101, productId: 201, assetVersionId: 41),
        );

        $stored = $repository->findById($entitlementId);

        $this->assertNotNull($stored);
        $this->assertSame(7, $stored->buyerId);
        $this->assertSame(101, $stored->orderItemId);
        $this->assertSame(201, $stored->productId);
        $this->assertSame(41, $stored->assetVersionId);
        $this->assertSame(EntitlementStatus::ACTIVE, $stored->status);

        $pairedSnapshot = DatabaseProvider::licenseSnapshotRepository()
            ->findById($stored->licenseSnapshotId);

        $this->assertNotNull($pairedSnapshot);
        $this->assertSame('USD', $pairedSnapshot->currency);
        $this->assertSame(1250000, $pairedSnapshot->priceMinor);
        $this->assertSame('v1', $pairedSnapshot->templateVersion);
        $this->assertSame('Desktop Commercial', $pairedSnapshot->terms['name'] ?? null);

        // Idempotency guard lookup.
        $this->assertSame($entitlementId, $repository->findByOrderItemId(101)?->id);
        $this->assertNull($repository->findByOrderItemId(999), 'Unissued order item returns null.');
    }

    public function testFindForBuyerIsBuyerScopedAndPaginated(): void
    {
        $this->insertOrderFixture(1, 'FM-2026-0001', 7, 'paid', 101, 201, 41);
        $this->insertOrderFixture(2, 'FM-2026-0002', 7, 'paid', 102, 202, 42);
        $this->insertOrderFixture(3, 'FM-2026-0003', 7, 'paid', 103, 203, 43);
        $this->insertOrderFixture(4, 'FM-2026-0004', 8, 'paid', 104, 201, 41);

        $repository = DatabaseProvider::entitlementRepository();

        $issued = [
            [7, 1, 101, 201, 41],
            [7, 2, 102, 202, 42],
            [7, 3, 103, 203, 43],
            [8, 4, 104, 201, 41],
        ];

        foreach ($issued as [$buyerId, $orderId, $orderItemId, $productId, $assetVersionId]) {
            $repository->insertWithSnapshot(
                LicenseSnapshot::fromOrderItem($this->orderItemRow($orderItemId, $productId, $assetVersionId), 'USD'),
                Entitlement::issue($buyerId, $orderId, $orderItemId, $productId, $assetVersionId),
            );
        }

        $page = $repository->findForBuyer(7, PageRequest::fromQuery(['page' => 1, 'perPage' => 2], ['id'], 'id'));

        $this->assertCount(2, $page->items);
        $this->assertSame(3, $page->total, 'Buyer #7 owns exactly three entitlements; buyer #8 stays invisible (LIC-004).');

        foreach ($page->items as $entitlement) {
            $this->assertSame(7, $entitlement->buyerId);
        }
    }

    public function testFindActiveForBuyerAndAssetVersionMatchesActiveOnly(): void
    {
        $this->insertOrderFixture(1, 'FM-2026-0001', 7, 'paid', 101, 201, 41);

        $repository = DatabaseProvider::entitlementRepository();

        $entitlementId = $repository->insertWithSnapshot(
            LicenseSnapshot::fromOrderItem($this->orderItemRow(101, 201, 41), 'USD'),
            Entitlement::issue(7, 1, 101, 201, 41),
        );

        $this->assertSame($entitlementId, $repository->findActiveForBuyerAndAssetVersion(7, 41)?->id);
        $this->assertNull($repository->findActiveForBuyerAndAssetVersion(7, 999));
        $this->assertNull($repository->findActiveForBuyerAndAssetVersion(8, 41), 'Other buyers never see the entitlement.');

        // Revoked no longer authorizes (STR-008 input).
        db()->table('entitlements')->update(['status' => 'revoked'], ['id' => $entitlementId]);

        $this->assertNull($repository->findActiveForBuyerAndAssetVersion(7, 41));
    }

    public function testChangeStatusCommandPersistsTrailAndEmitsEvent(): void
    {
        $this->insertOrderFixture(1, 'FM-2026-0001', 7, 'paid', 101, 201, 41);

        $repository = DatabaseProvider::entitlementRepository();
        $outbox     = new SpyOutbox();
        $audit      = new SpyAuditWriter();

        $entitlementId = $repository->insertWithSnapshot(
            LicenseSnapshot::fromOrderItem($this->orderItemRow(101, 201, 41), 'USD'),
            Entitlement::issue(7, 1, 101, 201, 41),
        );

        $command = new ChangeEntitlementStatus($repository, $outbox, $audit, new FixedClock());

        $command->handle(99, $entitlementId, 'revoked', 'support revocation — case #77');

        $stored = $repository->findById($entitlementId);

        $this->assertSame(EntitlementStatus::REVOKED, $stored->status);
        $this->assertSame('support revocation — case #77', $stored->statusReason);
        $this->assertSame('2026-12-18 12:00:00', $stored->statusChangedAt?->format('Y-m-d H:i:s'));

        $this->assertSame(['license.entitlement_status_changed'], $outbox->eventNames());

        $event = $outbox->events[0];

        $this->assertSame(
            [
                'entitlement_id' => $entitlementId,
                'from'           => 'active',
                'to'             => 'revoked',
                'reason'         => 'support revocation — case #77',
            ],
            $event->payload(),
        );

        $this->assertCount(1, $audit->targetIdsFor('license.entitlement_status_changed'));

        // Illegal second revocation is guarded (revoked -> revoked).
        $this->expectException(InvalidTransitionException::class);

        $command->handle(99, $entitlementId, 'revoked', 'duplicate');
    }

    public function testEntitlementQueryListsBuyerLibraryRows(): void
    {
        $this->insertOrderFixture(1, 'FM-2026-0001', 7, 'paid', 101, 201, 41);

        $repository = DatabaseProvider::entitlementRepository();

        $repository->insertWithSnapshot(
            LicenseSnapshot::fromOrderItem($this->orderItemRow(101, 201, 41), 'USD'),
            Entitlement::issue(7, 1, 101, 201, 41),
        );

        $page = DatabaseProvider::entitlementQuery()->listForBuyer(
            7,
            PageRequest::fromQuery([], ['id'], 'id'),
        );

        $this->assertSame(1, $page->total);
        $this->assertInstanceOf(EntitlementSummary::class, $page->items[0]);

        $summary = $page->items[0];

        $this->assertSame('Product 201', $summary->productDisplayName);
        $this->assertSame('FM-2026-0001', $summary->orderNumber);
        $this->assertSame('active', $summary->status);
        $this->assertSame('Desktop Commercial', $summary->terms['name'] ?? null);

        $this->assertSame([], DatabaseProvider::entitlementQuery()->listForBuyer(8, PageRequest::fromQuery([], ['id'], 'id'))->items);
    }

    public function testEntitlementQueryDetailAndAuthorizationReads(): void
    {
        $this->insertOrderFixture(1, 'FM-2026-0001', 7, 'paid', 101, 201, 41);

        $repository = DatabaseProvider::entitlementRepository();
        $query      = DatabaseProvider::entitlementQuery();

        $entitlementId = $repository->insertWithSnapshot(
            LicenseSnapshot::fromOrderItem($this->orderItemRow(101, 201, 41), 'USD'),
            Entitlement::issue(7, 1, 101, 201, 41),
        );

        $detail = $query->findForBuyer(7, $entitlementId);

        $this->assertInstanceOf(EntitlementDetail::class, $detail);
        $this->assertSame('v1', $detail?->templateVersion);
        $this->assertSame(1250000, $detail?->priceMinor);
        $this->assertSame(64, strlen((string) $detail?->receiptHash));

        // IDOR guard: other buyer gets null (LIC-004 scoping).
        $this->assertNull($query->findForBuyer(8, $entitlementId));

        // STR-008 authorization read: active entitlement for the version.
        $authorized = $query->findActiveForAssetVersion(7, 41);

        $this->assertSame($entitlementId, $authorized?->id);
        $this->assertNull($query->findActiveForAssetVersion(7, 999));
    }

    public function testReceiptQueryReturnsVerifiableViewModel(): void
    {
        $this->insertOrderFixture(1, 'FM-2026-0001', 7, 'paid', 101, 201, 41);

        $repository = DatabaseProvider::entitlementRepository();

        $entitlementId = $repository->insertWithSnapshot(
            LicenseSnapshot::fromOrderItem($this->orderItemRow(101, 201, 41), 'USD'),
            Entitlement::issue(7, 1, 101, 201, 41),
        );

        $receipt = DatabaseProvider::licenseReceiptQuery()->receiptFor(7, $entitlementId);

        $this->assertNotNull($receipt);
        $this->assertSame('FM-2026-0001', $receipt['order']['order_number']);
        $this->assertSame('paid', $receipt['order']['status']);
        $this->assertSame('Product 201', $receipt['item']['product_display_name']);
        $this->assertSame('Desktop Commercial', $receipt['license']['terms']['name'] ?? null);
        $this->assertSame('v1', $receipt['license']['template_version']);
        $this->assertSame(1250000, $receipt['license']['price_minor']);

        $expectedHash = hash('sha256', implode('|', ['FM-2026-0001', (string) $entitlementId, 'v1', '1250000']));

        $this->assertSame($expectedHash, $receipt['verification_hash'], 'LIC-006: deterministic digest of stored facts.');

        // Buyer-scoped evidence: other buyers never get the receipt.
        $this->assertNull(DatabaseProvider::licenseReceiptQuery()->receiptFor(8, $entitlementId));
    }

    // ----------------------------------------------------------------
    // Stand-ins (FK-target tables owned by other modules; Asset-module
    // migration-test pattern) + fixtures
    // ----------------------------------------------------------------

    private function ensureUsersStandIn(): void
    {
        if (! \Tests\Support\Table::exists('users')) {
            $forge = \Config\Database::forge();
            $forge->addField([
                'id'   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
                'email' => ['type' => 'VARCHAR', 'constraint' => 255],
            ]);
            $forge->addPrimaryKey('id');
            $forge->createTable('users', true);
        }

        // The shared schema keeps the REAL (once-migrated) users table, so
        // the guard above skips creation but the fixture ROWS are still
        // required by every FK the order/license chain references.
        foreach ([3, 7, 8, 99] as $id) {
            if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() === null) {
                db()->table('users')->insert(['id' => $id, 'email' => sprintf('entitlement-user-%d@example.test', $id)]);
            }
        }
    }

    /**
     * FK parents for the frozen order/license chain on the REAL shared
     * schema (the old forge stand-ins only ran when the tables were
     * missing — never on the shared lane).
     */
    private function ensureFixtureParents(): void
    {
        // products.font_family_id is UNIQUE (1:1 family-product, CAT-001
        // invariant) — one fixture family per product id.
        \Tests\Support\Catalog\CatalogTestDatabase::licenseTemplate(1);

        foreach ([201, 202, 203] as $productId) {
            if (db()->table('products')->select('id')->where('id', $productId)->limit(1)->get()->getRowArray() === null) {
                $familyId = \Tests\Support\Catalog\CatalogTestDatabase::family(sprintf('Entitlement Fixture Family %d', $productId));
                db()->table('products')->insert([
                    'id'             => $productId,
                    'creator_id'      => 3,
                    'font_family_id' => $familyId,
                    'slug'           => sprintf('product-%d', $productId),
                    'display_name'   => sprintf('Product %d', $productId),
                    'status'         => 'published',
                    'version'        => 1,
                    'created_at'     => '2026-12-18 10:00:00',
                    'updated_at'     => '2026-12-18 10:00:00',
                ]);
            }
        }

        if (db()->table('product_license_options')->select('id')->where('id', 11)->limit(1)->get()->getRowArray() === null) {
            db()->table('product_license_options')->insert([
                'id'                 => 11,
                'product_id'         => 201,
                'license_template_id' => 1,
                'created_at'         => '2026-12-18 10:00:00',
                'updated_at'         => '2026-12-18 10:00:00',
            ]);
        }

        foreach ([41, 42, 43] as $versionId) {
            if (db()->table('asset_versions')->select('id')->where('id', $versionId)->limit(1)->get()->getRowArray() !== null) {
                continue;
            }

            db()->table('assets')->insert([
                'user_id'     => 3,
                'asset_class' => 'private-master',
                'kind'        => 'font-file',
                'created_at'  => '2026-12-18 10:00:00',
                'updated_at'  => '2026-12-18 10:00:00',
            ]);
            $assetId = (int) db()->insertID();

            db()->table('asset_versions')->insert([
                'id'          => $versionId,
                'asset_id'    => $assetId,
                'version_no'  => 1,
                'object_key'  => sprintf('private/entitlementFixture%05d.otf', $versionId),
                'status'      => 'ready',
                'uploaded_by' => 3,
                'created_at'  => '2026-12-18 10:00:00',
                'updated_at'  => '2026-12-18 10:00:00',
            ]);
        }
    }

    private function ensureProductsStandIn(): void
    {
        if (\Tests\Support\Table::exists('products')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id'   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'slug' => ['type' => 'VARCHAR', 'constraint' => 191],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('products', true);

        db()->table('products')->insert(['id' => 201, 'slug' => 'product-201']);
        db()->table('products')->insert(['id' => 202, 'slug' => 'product-202']);
        db()->table('products')->insert(['id' => 203, 'slug' => 'product-203']);
    }

    private function ensureAssetVersionsStandIn(): void
    {
        if (\Tests\Support\Table::exists('asset_versions')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('asset_versions', true);

        db()->table('asset_versions')->insert(['id' => 41]);
        db()->table('asset_versions')->insert(['id' => 42]);
        db()->table('asset_versions')->insert(['id' => 43]);
    }

    private function ensureLicenseTemplatesStandIn(): void
    {
        if (\Tests\Support\Table::exists('license_templates')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id'   => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'name' => ['type' => 'VARCHAR', 'constraint' => 191],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('license_templates', true);

        db()->table('license_templates')->insert(['id' => 1, 'name' => 'Desktop Commercial']);
    }

    private function ensureProductLicenseOptionsStandIn(): void
    {
        if (\Tests\Support\Table::exists('product_license_options')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id'                 => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true, 'auto_increment' => true],
            'product_id'         => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
            'license_template_id' => ['type' => 'BIGINT', 'constraint' => 20, 'unsigned' => true],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('product_license_options', true);

        db()->table('product_license_options')->insert(['id' => 11, 'product_id' => 201, 'license_template_id' => 1]);
    }

    /**
     * orders stand-in carries the FULL frozen OrderWithItems order-row
     * projection (the columns EntitlementQuery/LicenseReceiptQuery join on).
     */
    private function ensureOrdersStandIn(): void
    {
        if (\Tests\Support\Table::exists('orders')) {
            return;
        }

        $forge = \Config\Database::forge();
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

    /** order_items stand-in mirrors the frozen item-row contract columns. */
    private function ensureOrderItemsStandIn(): void
    {
        if (\Tests\Support\Table::exists('order_items')) {
            return;
        }

        $forge = \Config\Database::forge();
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

    /**
     * Frozen item fixture matching the OrderWithItems item-row contract.
     *
     * @return array<string, mixed>
     */
    private function orderItemRow(int $orderItemId, int $productId, ?int $assetVersionId): array
    {
        return [
            'id'                 => $orderItemId,
            'order_id'           => 1,
            'product_id'         => $productId,
            'product_slug'       => sprintf('product-%d', $productId),
            'product_display_name' => sprintf('Product %d', $productId),
            'creator_id'         => 3,
            'creator_display_name' => 'Fixture Creator',
            'license_option_id'  => 11,
            // Decoded array — the seam contract (OrderSnapshotQuery rows
            // carry the DECODED snapshot; fromOrderItem expects an array).
            // insertOrderFixture() re-encodes for the DB row.
            'license_snapshot'   => [
                'template_id'      => 1,
                'name'             => 'Desktop Commercial',
                'description'      => 'Fixture license terms.',
                'template_version' => 'v1',
                'usage_limits'     => [['kind' => 'desktop', 'limit' => 5]],
            ],
            'asset_version_id'   => $assetVersionId,
            'unit_price_minor'   => 1250000,
            'discount_minor'     => 0,
            'fee_minor'          => 0,
            'total_minor'        => 1250000,
            'quantity'           => 1,
            // order_items.created_at is NOT NULL without default (insert-only
            // child: no updated_at, no soft deletes) — staging must supply it.
            'created_at'         => '2026-12-18 10:00:00',
        ];
    }

    /**
     * Seed an orders + order_items pair (FK-satisfied) for direct row tests.
     */
    private function insertOrderFixture(
        int $orderId,
        string $orderNumber,
        int $buyerId,
        string $status,
        int $orderItemId,
        int $productId,
        ?int $assetVersionId,
    ): void {
        db()->table('orders')->insert([
            'id'             => $orderId,
            'order_number'   => $orderNumber,
            'buyer_id'       => $buyerId,
            'status'         => $status,
            'currency'       => 'USD',
            'subtotal_minor' => 1250000,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'created_at'     => '2026-12-18 10:00:00',
            'updated_at'     => '2026-12-18 10:00:00',
            'tax_minor'      => 0,
            'total_minor'    => 1250000,
            'idempotency_key' => 'test-' . $orderId,
            'placed_at'      => '2026-12-18 12:00:00',
            'paid_at'        => '2026-12-18 12:05:00',
        ]);

        $itemRow = $this->orderItemRow($orderItemId, $productId, $assetVersionId);

        // Storage shape: the order_items row carries the snapshot as JSON
        // text; the fixture keeps it decoded for seam-contract consumers.
        $itemRow['license_snapshot'] = json_encode($itemRow['license_snapshot']);

        db()->table('order_items')->insert($itemRow);
    }

    /**
     * Direct entitlements row (bypasses the repository pair-insert).
     */
    private function insertEntitlementFixture(
        int $buyerId,
        int $orderId,
        int $orderItemId,
        int $productId,
        ?int $assetVersionId,
        string $status = 'active',
    ): void {
        $snapshotId = (int) db()->table('license_snapshots')->insert([
            'order_item_id'      => $orderItemId,
            'license_option_id'  => 11,
            'license_template_id' => 1,
            'terms_snapshot'     => '{"name":"Desktop Commercial","template_version":"v1"}',
            'currency'           => 'USD',
            'price_minor'        => 1250000,
            'template_version'   => 'v1',
        ]);

        db()->table('entitlements')->insert([
            'buyer_id'           => $buyerId,
            'order_id'           => $orderId,
            'order_item_id'      => $orderItemId,
            'product_id'         => $productId,
            'asset_version_id'   => $assetVersionId,
            'license_snapshot_id' => $snapshotId,
            'status'             => $status,
            'created_at'         => '2026-12-18 12:10:00',
            'updated_at'         => '2026-12-18 12:10:00',
        ]);
    }

    /**
     * PM-RIDER-02 (ledger-sweep A1 / PM3-CAT-08): the entitlement status
     * change boundary — a FAILING audit write inside the boundary must
     * roll the status write back (the ADM-01/CRE-03 failure-injection
     * recipe on the REAL repository: the conditional update is a physical
     * DB write inside the boundary, so the rollback is physical).
     *
     * Regression pin across the batch's floor: the thrown-failure rollback
     * held before (the manual catch) and must hold identically with the
     * fail-closed transStatus floor added before the final commit.
     */
    public function testAFailingAuditWriteRollsTheStatusChangeBack(): void
    {
        // orderItemRow() pins order_id = 1 — the fixture follows it (the
        // tearDown truncation keeps every lane's rows private).
        $this->insertOrderFixture(1, 'FM-2026-0002', 7, 'paid', 102, 201, 41);

        $repository = DatabaseProvider::entitlementRepository();

        $entitlementId = $repository->insertWithSnapshot(
            LicenseSnapshot::fromOrderItem($this->orderItemRow(102, 201, 41), 'USD'),
            Entitlement::issue(7, 1, 102, 201, 41),
        );

        $outbox = new SpyOutbox();
        $audit  = new class () implements \Common\Contracts\AuditWriterInterface {
            public function record(
                string $action,
                string $targetType,
                int|string|null $targetId,
                array $context = [],
            ): void {
                throw new \RuntimeException('audit_logs insert failed (boundary lane)');
            }
        };

        $command = new ChangeEntitlementStatus($repository, $outbox, $audit, new FixedClock());

        try {
            $command->handle(99, $entitlementId, 'revoked', 'boundary lane revocation');
            $this->fail('The failing audit write must roll the status change back.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $stored = $repository->findById($entitlementId);

        // The PHYSICAL rollback assertion: the conditional status write is
        // a real DB row inside the boundary, so the rollback must land. (The
        // SpyOutbox is an in-memory fake — it records the append CALL, which
        // the DB rollback cannot undo, so the outbox row itself is asserted
        // by the thrown-failure lane set, not by the spy.)
        $this->assertSame(EntitlementStatus::ACTIVE, $stored->status, 'PM3-CAT-08: the revocation never landed without its audit row.');
    }
}
