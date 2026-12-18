<?php

declare(strict_types=1);

namespace Tests\Support\Order;

use Modules\Asset\Database\Migrations\CreateAssetTables;
use Modules\Catalog\Database\Migrations\CreateCatalogTables;
use Modules\Catalog\Database\Migrations\CreateProductLicenseOptions;
use Modules\License\Database\Migrations\CreateLicenseTemplates;
use Modules\Order\Database\Migrations\CreateOrderTables;

/**
 * Shared Order feature/integration staging helpers (mirrors
 * Tests\Support\Catalog\CatalogTestDatabase): the Order tables reference
 * users (Shield), products, product_license_options and asset_versions,
 * so the SQLite test lane stages those parent tables FIRST (production
 * migration order: 0001 users … 0140 license_templates … 0200 catalog …
 * 0220 product_license_options … 0300 asset tables … 0700 order tables).
 */
final class OrderTestDatabase
{
    /**
     * Full staging: parent module tables + the order tables + user rows.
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

        self::ensureOrderTables();

        foreach ($userIds as $id) {
            self::user($id);
        }
    }

    /**
     * Tear down the full staging (reverse dependency order).
     */
    public static function regressAll(): void
    {
        if (db()->tableExists('order_status_histories') || db()->tableExists('order_items') || db()->tableExists('orders')) {
            (new CreateOrderTables())->down();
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
     * Stage the Order module tables (migration 0700).
     */
    public static function ensureOrderTables(): void
    {
        if (db()->tableExists('orders')) {
            return;
        }

        (new CreateOrderTables())->up();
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
            'email' => sprintf('order-user-%d@example.test', $id),
        ]);

        return $id;
    }

    /**
     * Minimal font family fixture (products FK anchor).
     */
    public static function family(string $familyName): int
    {
        db()->table('font_families')->insert([
            'family_name' => $familyName,
            'foundry'     => 'Order Test Foundry',
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ]);

        $row = db()->table('font_families')
            ->select('id')
            ->where('family_name', $familyName)
            ->orderBy('id', 'DESC')
            ->limit(1)
            ->get()
            ->getRowArray();

        return (int) $row['id'];
    }

    /**
     * Minimal product fixture (order_items FK anchor).
     *
     * @param array<string, mixed> $overrides
     */
    public static function product(int $creatorId, int $familyId, string $slug, array $overrides = []): int
    {
        db()->table('products')->insert(array_merge([
            'creator_id'     => $creatorId,
            'font_family_id' => $familyId,
            'slug'           => $slug,
            'display_name'   => sprintf('%s Display', $slug),
            'status'         => 'published',
            'version'        => 1,
            'created_at'     => '2026-12-18 10:00:00',
            'updated_at'     => '2026-12-18 10:00:00',
        ], $overrides));

        $row = db()->table('products')->select('id')->where('slug', $slug)->limit(1)->get()->getRowArray();

        return (int) $row['id'];
    }

    /**
     * Minimal license template + product_license_option pair; returns the
     * option id (order_items FK anchor).
     */
    public static function licenseOption(int $productId, int $templateId = 1): int
    {
        $template = db()->table('license_templates')->select('id')->where('id', $templateId)->limit(1)->get()->getRowArray();

        if ($template === null) {
            db()->table('license_templates')->insert([
                'id'        => $templateId,
                'name'      => sprintf('License %d', $templateId),
                'slug'      => sprintf('license-%d', $templateId),
                'is_active' => 1,
            ]);
        }

        $existing = db()->table('product_license_options')
            ->select('id')
            ->where('product_id', $productId)
            ->where('license_template_id', $templateId)
            ->limit(1)
            ->get()
            ->getRowArray();

        if ($existing !== null) {
            return (int) $existing['id'];
        }

        db()->table('product_license_options')->insert([
            'product_id'          => $productId,
            'license_template_id' => $templateId,
            'price_override'      => null,
            'is_default'          => 1,
            'is_active'           => 1,
            'created_at'          => '2026-12-18 10:00:00',
            'updated_at'          => '2026-12-18 10:00:00',
        ]);

        return (int) db()->insertID();
    }

    /**
     * Minimal asset + ready asset_version pair (order_items FK anchor);
     * returns the version id.
     */
    public static function assetVersion(int $uploaderId): int
    {
        db()->table('assets')->insert([
            'user_id' => $uploaderId,
            'asset_class' => 'private-master',
            'kind'        => 'font-file',
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ]);

        $assetId = (int) db()->insertID();

        db()->table('asset_versions')->insert([
            'asset_id'    => $assetId,
            'version_no'  => 1,
            'object_key'  => sprintf('private/m/order-%d.otf', $assetId),
            'status'      => 'ready',
            'uploaded_by' => $uploaderId,
            'created_at'  => '2026-12-18 10:00:00',
            'updated_at'  => '2026-12-18 10:00:00',
        ]);

        return (int) db()->insertID();
    }

    /**
     * Order row fixture (explicit columns; defaults mirror PlaceOrder
     * output shape).
     *
     * @param array<string, mixed> $overrides
     */
    public static function order(int $buyerId, string $orderNumber, array $overrides = []): int
    {
        db()->table('orders')->insert(array_merge([
            'order_number'   => $orderNumber,
            'buyer_id'       => $buyerId,
            'status'         => 'pending_payment',
            'currency'       => 'USD',
            'subtotal_minor' => 0,
            'total_minor'    => 0,
            'idempotency_key' => sprintf('key-%s', $orderNumber),
            'placed_at'      => '2026-12-18 10:00:00',
            'created_at'     => '2026-12-18 10:00:00',
            'updated_at'    => '2026-12-18 10:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Order item row fixture (explicit columns; license_snapshot default
     * carries the template name the views surface).
     *
     * @param array<string, mixed> $overrides
     */
    public static function item(int $orderId, int $productId, int $creatorId, int $licenseOptionId, array $overrides = []): int
    {
        db()->table('order_items')->insert(array_merge([
            'order_id'             => $orderId,
            'product_id'           => $productId,
            'product_slug'         => sprintf('product-%d', $productId),
            'product_display_name' => sprintf('Product %d', $productId),
            'creator_id'           => $creatorId,
            'creator_display_name' => sprintf('Creator %d', $creatorId),
            'license_option_id'    => $licenseOptionId,
            'license_snapshot'     => '{"template_name":"Desktop License","version":1}',
            'unit_price_minor'     => 1000,
            'total_minor'          => 1000,
            'quantity'             => 1,
            'created_at'           => '2026-12-18 10:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * Status history row fixture.
     *
     * @param array<string, mixed> $overrides
     */
    public static function history(int $orderId, ?string $from, string $to, array $overrides = []): int
    {
        db()->table('order_status_histories')->insert(array_merge([
            'order_id'    => $orderId,
            'from_status' => $from,
            'to_status'   => $to,
            'created_at'  => '2026-12-18 10:00:00',
        ], $overrides));

        return (int) db()->insertID();
    }
}
