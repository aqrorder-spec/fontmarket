<?php

declare(strict_types=1);

namespace Tests\Support\Delivery;

use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Modules\Catalog\Database\Migrations\CreateProductLicenseOptions;
use Modules\Delivery\Database\Migrations\CreateDeliveryTables;
use Modules\License\Database\Migrations\CreateLicenseSnapshotsEntitlements;
use Modules\License\Database\Migrations\CreateLicenseTemplates;
use Modules\Order\Database\Migrations\CreateOrderTables;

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

        if (! \Tests\Support\Table::exists('license_templates')) {
            (new CreateLicenseTemplates())->up();
        }

        if (! \Tests\Support\Table::exists('products')) {
            (new CreateCatalogTables())->up();
        }

        if (! \Tests\Support\Table::exists('product_license_options')) {
            (new CreateProductLicenseOptions())->up();
        }

        if (! \Tests\Support\Table::exists('asset_versions')) {
            (new CreateAssetTables())->up();
        }

        if (! \Tests\Support\Table::exists('orders')) {
            // orders/order_items (Order module, 0700) are the FK parents of
            // the entitlement chain staged by ensureEntitlement() below.
            (new CreateOrderTables())->up();
        }

        if (! \Tests\Support\Table::exists('entitlements')) {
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
     * Tear down the full staging: rows only, FK-safe order (see
     * Tests\Support\Table::truncateMaster()).
     */
    public static function regressAll(): void
    {
        \Tests\Support\Table::truncateMaster();
    }

    /**
     * Minimal users stand-in (Shield owns the real users migrations).
     */
    public static function ensureUsersTable(): void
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
     * Stage the Delivery module tables (migration 1000).
     */
    public static function ensureDeliveryTables(): void
    {
        if (\Tests\Support\Table::exists('download_grants')) {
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
            // Shape-valid ObjectKey (root/22-char-id.ext): the REAL
            // AssetVersionRepository hydrates through ObjectKey::fromString
            // on the authenticated stream route — the fixture key must
            // satisfy the server-minted key contract (STR-002).
            'object_key'  => sprintf('private/dlv%019d.otf', $assetId % 10**19),
            'status'      => 'ready',
            'content_type' => 'font/otf',
            'uploaded_by' => $uploaderId,
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ]);

        return (int) db()->insertID();
    }

    /**
     * Download-grant row fixture (explicit columns; issued + proxied by
     * default). The entitlement id is REALIZED here: the lane enforces FKs
     * (PRAGMA foreign_keys = ON since the shared-schema redesign), so a
     * synthetic entitlement id without a parent row is rejected —
     * ensureEntitlement() stages the full order→item→snapshot→entitlement
     * chain idempotently before the grant insert.
     *
     * @param array<string, mixed> $overrides
     */
    public static function grant(int $entitlementId, int $buyerId, int $assetVersionId, array $overrides = []): string
    {
        self::ensureEntitlement($entitlementId, $buyerId, $assetVersionId);

        $grantRef = 'DG-' . bin2hex(random_bytes(8));

        db()->table('download_grants')->insert(array_merge([
            'grant_ref'       => $grantRef,
            'entitlement_id'  => $entitlementId,
            'buyer_id'        => $buyerId,
            'asset_version_id' => $assetVersionId,
            'object_key'      => 'private/delivery-grant-00000001.otf',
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

    /**
     * Stage a REAL entitlement row (id = $entitlementId) with its full
     * FK-honest parent chain: users → font family/product/license option →
     * orders → order_items → license_snapshots → entitlements. Idempotent on
     * the entitlement id; safe to call repeatedly inside one test.
     *
     * The old lane left entitlement ids synthetic ("SQLite does not enforce
     * FKs") — that assumption died with the shared-schema redesign
     * (PRAGMA foreign_keys = ON), so every download_grants fixture now needs
     * this parent row to exist.
     */
    public static function ensureEntitlement(int $entitlementId, int $buyerId, int $assetVersionId): void
    {
        $existing = db()->table('entitlements')->select('id')->where('id', $entitlementId)->limit(1)->get()->getRowArray();

        if ($existing !== null) {
            return;
        }

        self::user($buyerId);
        self::user(3); // fixture creator (order_items.creator_id FK)

        $familyId  = \Tests\Support\Catalog\CatalogTestDatabase::family('Delivery Fixture Family');
        $productId = \Tests\Support\Catalog\CatalogTestDatabase::product(3, $familyId, 'delivery-entitlement-product', 'published');
        $templateId = \Tests\Support\Catalog\CatalogTestDatabase::licenseTemplate(1);
        $optionId  = \Tests\Support\Catalog\CatalogTestDatabase::licenseOption($productId, $templateId);

        db()->table('orders')->insert([
            'order_number'    => 'FM-DLV-' . $entitlementId,
            'buyer_id'        => $buyerId,
            'status'          => 'fulfilled',
            'currency'        => 'USD',
            'subtotal_minor'  => 1250000,
            'discount_minor'  => 0,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'     => 1250000,
            'idempotency_key' => 'delivery-ent-' . $entitlementId,
            'placed_at'       => '2026-12-18 10:00:00',
            'paid_at'         => '2026-12-18 10:00:00',
            'created_at'      => '2026-12-18 10:00:00',
            'updated_at'      => '2026-12-18 10:00:00',
        ]);

        $orderId = (int) db()->insertID();

        db()->table('order_items')->insert([
            'order_id'           => $orderId,
            'product_id'         => $productId,
            'product_slug'       => 'delivery-entitlement-product',
            'product_display_name' => 'Delivery Fixture Product',
            'creator_id'         => 3,
            'creator_display_name' => 'Delivery Fixture Creator',
            'license_option_id'  => $optionId,
            'license_snapshot'   => json_encode([
                'template_id'      => $templateId,
                'name'             => 'Desktop Commercial',
                'description'      => 'Fixture license terms.',
                'template_version' => 'v1',
                'usage_limits'     => [['kind' => 'desktop', 'limit' => 5]],
            ]),
            'asset_version_id'   => $assetVersionId,
            'unit_price_minor'   => 1250000,
            'discount_minor'     => 0,
            'fee_minor'          => 0,
            'total_minor'        => 1250000,
            'quantity'           => 1,
            'created_at'         => '2026-12-18 10:00:00',
        ]);

        $orderItemId = (int) db()->insertID();

        db()->table('license_snapshots')->insert([
            'order_item_id'      => $orderItemId,
            'license_option_id'  => $optionId,
            'license_template_id' => $templateId,
            'terms_snapshot'     => json_encode([
                'template_id'      => $templateId,
                'name'             => 'Desktop Commercial',
                'description'      => 'Fixture license terms.',
                'template_version' => 'v1',
                'usage_limits'     => [['kind' => 'desktop', 'limit' => 5]],
            ]),
            'currency'           => 'USD',
            'price_minor'        => 1250000,
            'template_version'   => 'v1',
            'created_at'         => '2026-12-18 10:00:00',
        ]);

        $snapshotId = (int) db()->insertID();

        db()->table('entitlements')->insert([
            'id'                 => $entitlementId,
            'buyer_id'           => $buyerId,
            'order_id'           => $orderId,
            'order_item_id'      => $orderItemId,
            'product_id'         => $productId,
            'asset_version_id'   => $assetVersionId,
            'license_snapshot_id' => $snapshotId,
            'status'             => 'active',
            'created_at'         => '2026-12-18 10:00:00',
            'updated_at'         => '2026-12-18 10:00:00',
        ]);
    }
}
