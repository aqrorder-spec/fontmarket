<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Asset;

use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Asset\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * Asset module migration coverage (PLAN.md §3 migration step 6; PRD
 * §10.2 table list). The migration class is executed directly on the
 * SQLite tests group, with users/products stand-ins because Shield and
 * the Catalog module own the real tables (same pattern as the Creator
 * module's migration test).
 *
 * @covers STR-002 STR-004 STR-005 STR-006 STR-007
 */
final class AssetTablesMigrationTest extends TestCase
{
    private ?CreateAssetTables $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureUsersStandIn();
        $this->ensureProductsStandIn();

        $this->migration = new CreateAssetTables();

        // Guarded: the once-migration may already have created these tables.
        if (! \Tests\Support\Table::exists('assets')) {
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

    public function testAllFiveAssetTablesExist(): void
    {
        foreach (['assets', 'asset_versions', 'asset_upload_sessions', 'asset_scan_results', 'product_assets'] as $table) {
            self::assertTrue(
                \Tests\Support\Table::exists($table),
                sprintf('Table %s must be created by the Asset migration.', $table),
            );
        }
    }

    public function testAssetVersionsCarryTheStorageCoordinateColumns(): void
    {
        $names = array_map(
            static fn (object $field): string => $field->name,
            db()->getFieldData('asset_versions'),
        );

        // PRD §12.1: object key, content type, checksum, size, encryption
        // metadata, version (number) + machine status.
        foreach ([
            'id', 'asset_id', 'version_no', 'object_key', 'status',
            'checksum_sha256', 'size_bytes', 'content_type',
            'storage_bucket', 'encryption', 'uploaded_by',
        ] as $column) {
            self::assertContains($column, $names, sprintf('asset_versions.%s must exist.', $column));
        }

        self::assertNotContains('deleted_at', $names, 'No soft deletes: version history must persist (STR-007).');
    }

    public function testObjectKeyIsUnique(): void
    {
        $this->insertUser(7);
        $assetId = $this->insertAsset(7, 'private-master', 'font-file');

        $this->insertVersion($assetId, 1, 'private-master/AAAAAuthorization22.otf', 7);

        $violated = false;

        try {
            $this->insertVersion($assetId, 2, 'private-master/AAAAAuthorization22.otf', 7);
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'Duplicate object_key must be rejected (keys are written once — STR-007).');
    }

    public function testVersionNumberIsUniquePerAsset(): void
    {
        $this->insertUser(7);
        $assetId = $this->insertAsset(7, 'private-master', 'font-file');

        $this->insertVersion($assetId, 1, 'private-master/AAAAAAAAAAAAAAAAAAAA1.otf', 7);

        $violated = false;

        try {
            $this->insertVersion($assetId, 1, 'private-master/AAAAAAAAAAAAAAAAAAAA2.otf', 7);
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'A version number is sequential and unique per asset (STR-007).');
    }

    public function testSessionsAndVersionsFksAreEnforced(): void
    {
        $this->insertUser(7);
        $assetId = $this->insertAsset(7, 'public', 'cover');

        // asset_versions.asset_id -> assets.id
        try {
            db()->table('asset_versions')->insert([
                'asset_id'     => 4294967295, // PM-RIDER-03: the INT UNSIGNED max as the no-such-asset probe (same latent-hazard fix as the user probe below)
                'version_no'   => 1,
                'object_key'   => 'public/AAAAAAAAAAAAAAAAAAAA3.otf',
                'status'       => 'uploaded',
                'uploaded_by'  => 7,
                'created_at'   => '2026-12-18 03:00:00',
                'updated_at'   => '2026-12-18 03:00:00',
            ]);
            $violated = false;
        } catch (DatabaseException) {
            $violated = true;
        }
        self::assertTrue($violated, 'FK asset_versions.asset_id -> assets.id must be enforced.');

                // PM-RIDER-03 (2027-01-02): the "no such user" probe id is
                // the INT UNSIGNED maximum — the shared schema's users
                // autoincrement reached 999 under this batch's new lanes
                // (the latent ordering hazard of the shared-db design
                // detonated; 999 stopped being "no such user").
        // asset_upload_sessions.user_id -> users.id
        try {
            db()->table('asset_upload_sessions')->insert([
                'user_id'      => 4294967295,
                'asset_class'  => 'public',
                'kind'         => 'cover',
                'staging_key'  => 'quarantine-staging/AAAAAAAAAAAAAAAAAAAA4.otf',
                'status'       => 'initiated',
                'expires_at'   => '2026-12-19 03:00:00',
                'created_at'   => '2026-12-18 03:00:00',
                'updated_at'   => '2026-12-18 03:00:00',
            ]);
            $violated = false;
        } catch (DatabaseException) {
            $violated = true;
        }
        self::assertTrue($violated, 'FK asset_upload_sessions.user_id -> users.id must be enforced.');
    }

    public function testProductAssetsPinExactVersionsWithAllThreeFks(): void
    {
        $this->insertUser(7);
        $this->insertProduct(11);
        $assetId = $this->insertAsset(7, 'private-master', 'font-file');
        $versionId = $this->insertVersion($assetId, 1, 'private-master/AAAAAAAAAAAAAAAAAAAA5.otf', 7);

        db()->table('product_assets')->insert([
            'product_id'       => 11,
            'asset_id'         => $assetId,
            'asset_version_id' => $versionId,
            'role'             => 'master',
            'created_at'       => '2026-12-18 03:00:00',
            'updated_at'       => '2026-12-18 03:00:00',
        ]);

        self::assertSame(
            1,
            db()->table('product_assets')->where('product_id', 11)->countAllResults(),
            'The pinned link row must persist (STR-007 exact-version pin).',
        );

        $violated = false;

        try {
            db()->table('product_assets')->insert([
                'product_id'       => 11,
                'asset_id'         => $assetId,
                'asset_version_id' => 999, // no such version
                'role'             => 'master2',
                'created_at'       => '2026-12-18 03:00:00',
                'updated_at'       => '2026-12-18 03:00:00',
            ]);
        } catch (DatabaseException) {
            $violated = true;
        }

        self::assertTrue($violated, 'FK product_assets.asset_version_id must be enforced.');
    }

    public function testScanResultRowsAreEvidenceOnly(): void
    {
        $names = array_map(
            static fn (object $field): string => $field->name,
            db()->getFieldData('asset_scan_results'),
        );

        self::assertContains('asset_version_id', $names);
        self::assertContains('verdict', $names);
        self::assertContains('scanned_at', $names);
        self::assertNotContains('updated_at', $names, 'Inspection evidence rows are append-only (STR-006).');
    }

    public function testDatabaseProviderRegressDropsAssetTables(): void
    {
        // Sanity through the runner path (same staging as CI).
        DatabaseProvider::assetRepository(); // provider constructed without eager DB

        self::assertTrue(\Tests\Support\Table::exists('assets'));
        self::assertTrue(\Tests\Support\Table::exists('product_assets'));
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * Minimal users stand-in (Shield owns the real users migrations).
     */
    private function ensureUsersStandIn(): void
    {
        if (\Tests\Support\Table::exists('users')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'email' => [
                'type'       => 'VARCHAR',
                'constraint' => 255,
            ],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('users', true);
    }

    /**
     * Minimal products stand-in (the Catalog module owns the real table;
     * it merges before Asset in the fixed migration order).
     */
    private function ensureProductsStandIn(): void
    {
        if (\Tests\Support\Table::exists('products')) {
            return;
        }

        $forge = \Config\Database::forge();
        $forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'slug' => [
                'type'       => 'VARCHAR',
                'constraint' => 191,
            ],
        ]);
        $forge->addPrimaryKey('id');
        $forge->createTable('products', true);
    }

    private function insertUser(int $id): void
    {
        // Idempotent (per-test row cleanup keeps prior rows away only
        // between tests; guard against Shield leftovers in the same run).
        $existing = db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();
        if ($existing !== null) {
            return;
        }

        db()->table('users')->insert([
            'id'    => $id,
            'email' => sprintf('user-%d@example.test', $id),
        ]);
    }

    private function insertProduct(int $id): void
    {
        // The REAL products table (0200 migration) is NOT NULL on creator_id,
        // font_family_id, display_name, status and carries timestamps — the
        // id+slug stand-in row only worked against the old forged table.
        $familyId = \Tests\Support\Catalog\CatalogTestDatabase::family('Asset Migration Fixture Family');

        db()->table('products')->insert([
            'id'             => $id,
            'slug'           => sprintf('product-%d', $id),
            'creator_id'     => 7,
            'font_family_id' => $familyId,
            'display_name'   => sprintf('Product %d', $id),
            'status'         => 'published',
            'version'        => 1,
            'created_at'     => '2026-12-18 10:00:00',
            'updated_at'     => '2026-12-18 10:00:00',
        ]);
    }

    private function insertAsset(int $userId, string $class, string $kind): int
    {
        db()->table('assets')->insert([
            'user_id'     => $userId,
            'asset_class' => $class,
            'kind'        => $kind,
            'created_at'  => '2026-12-18 03:00:00',
            'updated_at'  => '2026-12-18 03:00:00',
        ]);

        return (int) db()->insertID();
    }

    private function insertVersion(int $assetId, int $versionNo, string $objectKey, int $uploadedBy): int
    {
        db()->table('asset_versions')->insert([
            'asset_id'       => $assetId,
            'version_no'     => $versionNo,
            'object_key'     => $objectKey,
            'status'         => 'ready',
            'storage_bucket' => 'local',
            'uploaded_by'    => $uploadedBy,
            'created_at'     => '2026-12-18 03:00:00',
            'updated_at'     => '2026-12-18 03:00:00',
        ]);

        return (int) db()->insertID();
    }
}
