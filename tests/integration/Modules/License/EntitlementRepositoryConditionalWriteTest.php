<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\License;

use Modules\License\Database\Migrations\CreateLicenseSnapshotsEntitlements;
use Modules\License\Domain\Entities\Entitlement;
use Modules\License\Domain\Entities\LicenseSnapshot;
use Modules\License\Domain\Enums\EntitlementStatus;
use Modules\License\Infrastructure\DatabaseProvider;
use Tests\Support\TestCase;

/**
 * PM2-LIC-02 remediation lane, repository half (PM-AUD-02 finding,
 * 2026-12-28): EntitlementRepository::updateStatus must become the
 * CONDITIONAL write — `WHERE id AND status = expectedFrom` + the
 * affected-rows verdict (the PM1-CHK-01 shape proven for checkout's
 * coupon/status writes, now on the License lane). The status ALWAYS
 * changes on a legal EntitlementStatus::MAP edge (active↔revoked, no
 * self-loops), so a zero-rows verdict is ALWAYS the raced/moved row —
 * no value-identical disambiguation is needed here.
 *
 * RED against the 2026-12-28 baseline: the old one-argument contract
 * has nowhere to put the expected source status — the TypeError IS the
 * finding's shape (the PM1 coupon-guard repo lanes' precedent).
 *
 * @covers PM2-LIC-02
 */
final class EntitlementRepositoryConditionalWriteTest extends TestCase
{
    private ?CreateLicenseSnapshotsEntitlements $migration = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ensureFixtureParents();

        $this->migration = new CreateLicenseSnapshotsEntitlements();

        if (! \Tests\Support\Table::exists('entitlements')) {
            $this->migration->up();
        }
    }

    protected function tearDown(): void
    {
        \Tests\Support\Table::truncateMaster();

        parent::tearDown();
    }

    public function testUpdateStatusMovesTheRowOnlyFromTheExpectedSourceStatus(): void
    {
        $repository   = DatabaseProvider::entitlementRepository();
        $entitlementId = $this->insertEntitlement();

        $stored = $repository->findById($entitlementId);

        $this->assertSame(EntitlementStatus::ACTIVE, $stored->status);

        $revoked = $stored->withStatus(
            EntitlementStatus::REVOKED,
            'support revocation — case #77',
            new \DateTimeImmutable('2026-12-18 12:00:00'),
        );

        // The legal move from ACTIVE: the conditional write lands.
        $this->assertTrue(
            $repository->updateStatus($revoked, EntitlementStatus::ACTIVE),
            'The conditional write lands for a row still in the expected source status.',
        );

        $this->assertSame(EntitlementStatus::REVOKED, $repository->findById($entitlementId)->status);
    }

    public function testUpdateStatusRefusesTheRowThatRacedPastTheExpectedStatus(): void
    {
        $repository    = DatabaseProvider::entitlementRepository();
        $entitlementId = $this->insertEntitlement();

        // The concurrent writer already moved the row to REVOKED.
        db()->table('entitlements')->update(
            ['status' => 'revoked', 'status_reason' => 'racing-writer'],
            ['id' => $entitlementId],
        );

        $stored = $repository->findById($entitlementId);

        $this->assertSame(EntitlementStatus::REVOKED, $stored->status);

        // Our stale ACTIVE→REVOKED transition: the predicate misses, the
        // write moves NOTHING, the racing writer's row stands.
        $stale = $stored->withStatus(
            EntitlementStatus::REVOKED,
            'support revocation — case #77',
            new \DateTimeImmutable('2026-12-18 12:00:00'),
        );

        $this->assertFalse(
            $repository->updateStatus($stale, EntitlementStatus::ACTIVE),
            'The conditional write refuses the row that left the expected source status.',
        );

        $row = db()->table('entitlements')->where('id', $entitlementId)->limit(1)->get()->getRowArray();

        $this->assertSame('revoked', $row['status']);
        $this->assertSame('racing-writer', $row['status_reason'], 'The racing writer\'s write stands — the loser never stomps.');
        $this->assertNull($row['status_changed_at'], 'The refused write leaves its own timestamps behind.');
    }

    public function testUpdateStatusRefusesAVanishedRow(): void
    {
        $repository    = DatabaseProvider::entitlementRepository();
        $entitlementId = $this->insertEntitlement();

        $stored = $repository->findById($entitlementId);

        db()->table('entitlements')->delete(['id' => $entitlementId]);

        // A vanished row (no delete path in production — belt only): the
        // conditional write must answer false, never a silent success.
        $this->assertFalse($repository->updateStatus($stored->withStatus(
            EntitlementStatus::REVOKED,
            null,
            new \DateTimeImmutable('2026-12-18 12:00:00'),
        ), EntitlementStatus::ACTIVE));
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    private function insertEntitlement(): int
    {
        $repository = DatabaseProvider::entitlementRepository();

        return $repository->insertWithSnapshot(
            LicenseSnapshot::fromOrderItem([
                'id'               => 101,
                'product_id'       => 201,
                'unit_price_minor' => 1250000,
                'license_snapshot' => ['name' => 'Desktop'],
            ], 'USD'),
            Entitlement::issue(7, 1, 101, 201, null),
        );
    }

    /**
     * FK parents for the minimal entitlement chain (users/products/orders/
     * order_items; the snapshot's license_option_id/license_template_id stay
     * NULL by construction so neither parent is required).
     */
    private function ensureFixtureParents(): void
    {
        foreach ([3, 7] as $id) {
            if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() === null) {
                db()->table('users')->insert(['id' => $id, 'email' => sprintf('conditional-user-%d@example.test', $id)]);
            }
        }

        if (db()->table('font_families')->select('id')->where('id', 900)->limit(1)->get()->getRowArray() === null) {
            db()->table('font_families')->insert([
                'id'          => 900,
                'family_name' => 'Conditional Fixture Family',
                'created_at'  => '2026-12-18 10:00:00',
                'updated_at'  => '2026-12-18 10:00:00',
            ]);
        }

        if (db()->table('products')->select('id')->where('id', 201)->limit(1)->get()->getRowArray() === null) {
            db()->table('products')->insert([
                'id'                => 201,
                'creator_id'        => 3,
                'font_family_id'    => 900,
                'slug'              => 'conditional-product-201',
                'display_name'      => 'Conditional Fixture Product',
                'price_amount_minor' => 1250000,
                'currency'          => 'USD',
                'status'            => 'published',
                'created_at'        => '2026-12-18 10:00:00',
                'updated_at'        => '2026-12-18 10:00:00',
            ]);
        }

        if (db()->table('orders')->select('id')->where('id', 1)->limit(1)->get()->getRowArray() === null) {
            db()->table('orders')->insert([
                'id'              => 1,
                'order_number'    => 'FM-COND-000000000001',
                'buyer_id'        => 7,
                'status'          => 'paid',
                'currency'        => 'USD',
                'subtotal_minor'  => 1250000,
                'discount_minor'  => 0,
                'fee_minor'       => 0,
                'tax_minor'       => 0,
                'total_minor'     => 1250000,
                'idempotency_key' => 'conditional-1',
                'placed_at'       => '2026-12-18 12:00:00',
                'paid_at'         => '2026-12-18 12:05:00',
                'created_at'      => '2026-12-18 10:00:00',
                'updated_at'      => '2026-12-18 10:00:00',
            ]);
        }

        // order_items.license_option_id carries a REAL FK — the option
        // (and its template parent) must exist BEFORE the item row.
        if (db()->table('license_templates')->select('id')->where('id', 1)->limit(1)->get()->getRowArray() === null) {
            db()->table('license_templates')->insert([
                'id'         => 1,
                'name'       => 'Conditional Fixture Template',
                'slug'       => 'conditional-fixture-template',
                'is_active'  => 1,
                'created_at' => '2026-12-18 10:00:00',
                'updated_at' => '2026-12-18 10:00:00',
            ]);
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

        if (db()->table('order_items')->select('id')->where('id', 101)->limit(1)->get()->getRowArray() === null) {
            db()->table('order_items')->insert([
                'id'                => 101,
                'order_id'          => 1,
                'product_id'        => 201,
                'product_slug'      => 'conditional-product-201',
                'product_display_name' => 'Conditional Fixture Product',
                'creator_id'        => 3,
                'creator_display_name' => 'Conditional Fixture Creator',
                'license_option_id' => 11,
                'license_snapshot'  => json_encode(['name' => 'Desktop']),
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
