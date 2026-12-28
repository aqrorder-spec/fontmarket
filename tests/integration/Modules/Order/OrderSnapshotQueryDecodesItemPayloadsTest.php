<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Order;

use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\Order\Application\Queries\OrderSnapshotQuery;
use Modules\Order\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * PM2-REM-01 lane-discovered defect pin (2026-12-28): OrderSnapshotQuery's
 * item rows must carry the license_snapshot DECODED (an array, never the
 * stored JSON text) — the previous union shape `$row + ['license_snapshot'
 * => decode(...)]` kept the raw STRING (the left side's key always exists
 * in the projection), so every REAL consumer of the frozen seam received
 * text, and LicenseSnapshot::fromOrderItem skipped every item as 'no
 * LIC-002 basis' — the real order.paid issuance path was a silent no-op
 * (granted 0, no entitlements, no markFulfilled) while the unit lanes'
 * fake snapshot query kept handing the decoded array directly.
 *
 * Surfaced first-hand by the MySQL issuance concurrency lane (run
 * 52345279409: both children clean with orderStatus 'paid', itemCount 2,
 * granted 0); this SQLite lane pins the decode on the fast suite so the
 * regression can never ride a fake again.
 *
 * @covers PM2-REM-01 (the lane-discovered decode defect)
 */
final class OrderSnapshotQueryDecodesItemPayloadsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureFixtureParents();
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testItemRowsCarryTheLicenseSnapshotDecoded(): void
    {
        $query = new OrderSnapshotQuery(
            DatabaseProvider::orderRepository(),
            DatabaseProvider::orderItemRepository(),
        );

        $snapshot = $query->orderWithItems(1);

        $this->assertNotNull($snapshot);
        $this->assertSame('paid', $snapshot->order['status']);
        $this->assertCount(1, $snapshot->items);

        $item = $snapshot->items[0];

        $this->assertIsArray(
            $item['license_snapshot'],
            'The frozen seam hands the DECODED payload — the raw JSON text is storage detail (the union shape kept it raw and the real issuance skipped every item).',
        );
        $this->assertSame('Desktop', $item['license_snapshot']['name']);
    }

    public function testTheRealIssuanceBasisIsConstructibleFromTheSnapshotRow(): void
    {
        $query = new OrderSnapshotQuery(
            DatabaseProvider::orderRepository(),
            DatabaseProvider::orderItemRepository(),
        );

        $item = $query->orderWithItems(1)->items[0];

        // The exact construction the issuance command performs per item —
        // the LIC-002 basis (throws when the payload is missing/raw text).
        $licenseSnapshot = LicenseSnapshot::fromOrderItem($item, 'USD');

        $this->assertSame('Desktop', $licenseSnapshot->terms['name']);
        $this->assertSame('USD', $licenseSnapshot->currency);
    }

    /**
     * FK parents for the minimal one-item paid-order chain (the
     * EntitlementRepositoryConditionalWriteTest fixture shape).
     */
    private function ensureFixtureParents(): void
    {
        foreach ([3, 7] as $id) {
            if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() === null) {
                db()->table('users')->insert(['id' => $id, 'email' => sprintf('snapshot-decode-user-%d@example.test', $id)]);
            }
        }

        if (db()->table('font_families')->select('id')->where('id', 901)->limit(1)->get()->getRowArray() === null) {
            db()->table('font_families')->insert([
                'id'          => 901,
                'family_name' => 'Snapshot Decode Family',
                'created_at'  => '2026-12-18 10:00:00',
                'updated_at'  => '2026-12-18 10:00:00',
            ]);
        }

        if (db()->table('products')->select('id')->where('id', 202)->limit(1)->get()->getRowArray() === null) {
            db()->table('products')->insert([
                'id'                => 202,
                'creator_id'        => 3,
                'font_family_id'    => 901,
                'slug'              => 'snapshot-decode-product-202',
                'display_name'      => 'Snapshot Decode Product',
                'price_amount_minor' => 1250000,
                'currency'          => 'USD',
                'status'            => 'published',
                'created_at'        => '2026-12-18 10:00:00',
                'updated_at'        => '2026-12-18 10:00:00',
            ]);
        }

        if (db()->table('license_templates')->select('id')->where('id', 2)->limit(1)->get()->getRowArray() === null) {
            db()->table('license_templates')->insert([
                'id'         => 2,
                'name'       => 'Snapshot Decode Template',
                'slug'       => 'snapshot-decode-template',
                'is_active'  => 1,
                'created_at' => '2026-12-18 10:00:00',
                'updated_at' => '2026-12-18 10:00:00',
            ]);
        }

        if (db()->table('product_license_options')->select('id')->where('id', 12)->limit(1)->get()->getRowArray() === null) {
            db()->table('product_license_options')->insert([
                'id'                 => 12,
                'product_id'         => 202,
                'license_template_id' => 2,
                'created_at'         => '2026-12-18 10:00:00',
                'updated_at'         => '2026-12-18 10:00:00',
            ]);
        }

        if (db()->table('orders')->select('id')->where('id', 2)->limit(1)->get()->getRowArray() === null) {
            db()->table('orders')->insert([
                'id'              => 2,
                'order_number'    => 'FM-SNAPDECODE-0000000001',
                'buyer_id'        => 7,
                'status'          => 'paid',
                'currency'        => 'USD',
                'subtotal_minor'  => 1250000,
                'discount_minor'  => 0,
                'fee_minor'       => 0,
                'tax_minor'       => 0,
                'total_minor'     => 1250000,
                'idempotency_key' => 'snapshot-decode-2',
                'placed_at'       => '2026-12-18 12:00:00',
                'paid_at'         => '2026-12-18 12:05:00',
                'created_at'      => '2026-12-18 10:00:00',
                'updated_at'      => '2026-12-18 10:00:00',
            ]);
        }

        if (db()->table('order_items')->select('id')->where('id', 102)->limit(1)->get()->getRowArray() === null) {
            db()->table('order_items')->insert([
                'id'                => 102,
                'order_id'          => 2,
                'product_id'        => 202,
                'product_slug'      => 'snapshot-decode-product-202',
                'product_display_name' => 'Snapshot Decode Product',
                'creator_id'        => 3,
                'creator_display_name' => 'Snapshot Decode Creator',
                'license_option_id' => 12,
                'license_snapshot'  => json_encode(['name' => 'Desktop', 'template_id' => 2], JSON_THROW_ON_ERROR),
                'asset_version_id'  => null,
                'unit_price_minor'  => 1250000,
                'discount_minor'    => 0,
                'fee_minor'         => 0,
                'total_minor'       => 1250000,
                'quantity'          => 1,
                'created_at'        => '2026-12-18 10:00:00',
            ]);
        }
    }
}
