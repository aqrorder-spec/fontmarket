<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Modules\Catalog\Database\Migrations\CreateProductLicenseOptions;
use Modules\Delivery\Database\Migrations\CreateDeliveryTables;
use Modules\License\Database\Migrations\CreateLicenseSnapshotsEntitlements;
use Modules\License\Database\Migrations\CreateLicenseTemplates;

/**
 * Shared Delivery feature/integration staging helpers (mirrors
 * Tests\Support\Order\OrderTestDatabase): the Delivery tables reference
 * users (Shield), asset_versions and entitlements, so the SQLite test lane
 * stages the parent tables FIRST (production migration order: 0001 users
 * … 0140 license_templates … 0200 catalog … 0220 product_license_options
 * … 0300 asset tables … 0900 license_snapshots/entitlements … 1000
 * delivery tables).
 *
 * Grant fixtures carry a SYNTHETIC entitlement id (self::SYNTHETIC
 * callers pass their own): the SQLite lane does not enforce FKs (CI4
 * leaves PRAGMA foreign_keys off), and the entitlements/order fixture
 * chain belongs to the License module's own staging lane — Delivery's
 * tests exercise the delivery tables, not License's fixture semantics.
 */
final class DeliveryTestDatabase
{
    /**
     * Full staging: parent module tables + the delivery tables + user rows.
     *
     * @param list<int> $userIds users to stage (idempotent)
     */
    public static function stageAll(array $userIds = []): void
    {
        self::ensureUsersTable();

        if (! db()->tableExists('license_templates')) {
            (new CreateLicenseTemplates())->up();
        }

        if (! db()->tableExists('products')) {
            (new CreateCatalogTables())->up();
        }

        if (! db()->tableExists('product_license_options')) {
            (new CreateProductLicenseOptions())->up();
        }

        if (! db()->tableExists('asset_versions')) {
            (new CreateAssetTables())->up();
        }

        if (! db()->tableExists('entitlements')) {
            // entitlements (+ license_snapshots) exist before the delivery
            // FK DDL references them.
            (new CreateLicenseSnapshotsEntitlements())->up();
        }

        self::ensureDeliveryTables();

        foreach ($userIds as $id) {
            self::user($id);
        }
    }

    /**
     * Tear down the full staging (reverse dependency order).
     */
    public static function regressAll(): void
    {
        if (db()->tableExists('download_events') || db()->tableExists('download_grants')) {
            (new CreateDeliveryTables())->down();
        }

        if (db()->tableExists('entitlements') || db()->tableExists('license_snapshots')) {
            (new CreateLicenseSnapshotsEntitlements())->down();
        }

        if (db()->tableExists('asset_versions')) {
            (new CreateAssetTables())->down();
        }

        if (db()->tableExists('product_license_options')) {
            (new CreateProductLicenseOptions())->down();
        }

        if (db()->tableExists('products')) {
            (new CreateCatalogTables())->down();
        }

        if (db()->tableExists('license_templates')) {
            (new CreateLicenseTemplates())->down();
        }
    }

    /**
     * Minimal users stand-in (Shield owns the real users migrations).
     */
    public static function ensureUsersTable(): void
    {
        if (db()->tableExists('users')) {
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
     * Stage the Delivery module tables (migration 1000).
     */
    public static function ensureDeliveryTables(): void
    {
        if (db()->tableExists('download_grants')) {
            return;
        }

        (new CreateDeliveryTables())->up();
    }

    /**
     * Idempotent user fixture.
     */
    public static function user(int $id): int
    {
        $existing = db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return $id;
        }

        db()->table('users')->insert([
            'id'    => $id,
            'email' => sprintf('delivery-user-%d@example.test', $id),
        ]);

        return $id;
    }

    /**
     * Minimal asset + ready asset_version pair (grants FK anchor);
     * returns the version id.
     */
    public static function assetVersion(int $uploaderId): int
    {
        db()->table('assets')->insert([
            'user_id'     => $uploaderId,
            'asset_class' => 'private-master',
            'kind'        => 'font-file',
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ]);

        $assetId = (int) db()->insertID();

        db()->table('asset_versions')->insert([
            'asset_id'    => $assetId,
            'version_no'  => 1,
            'object_key'  => sprintf('private/m/delivery-%d.otf', $assetId),
            'status'      => 'ready',
            'uploaded_by' => $uploaderId,
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ]);

        return (int) db()->insertID();
    }

    /**
     * Download-grant row fixture (explicit columns; issued + proxied by
     * default). The entitlement id is synthetic on purpose (see class
     * docblock). Returns the generated grant_ref.
     *
     * @param array<string, mixed> $overrides
     */
    public static function grant(int $entitlementId, int $buyerId, int $assetVersionId, array $overrides = []): string
    {
        $grantRef = 'DG-' . bin2hex(random_bytes(8));

        db()->table('download_grants')->insert(array_merge([
            'grant_ref'       => $grantRef,
            'entitlement_id'  => $entitlementId,
            'buyer_id'        => $buyerId,
            'asset_version_id' => $assetVersionId,
            'object_key'      => sprintf('private/m/delivery-grant.otf'),
            'delivery_mode'   => 'proxied',
            'url'             => null,
            'status'          => 'issued',
            'attempts'        => 0,
            'expires_at'      => '2026-12-18 10:05:00',
            'created_at'      => '2026-12-18 10:00:00',
            'updated_at'      => '2026-12-18 10:00:00',
        ], $overrides));

        return $grantRef;
    }
}
