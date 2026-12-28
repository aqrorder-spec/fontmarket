<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM2-REM-01 (PM-AUD-02 findings PM2-DEL-02 + PM2-DEL-01, 2026-12-28):
 * the Delivery module had NO real-database concurrency lane — the
 * DEL-001 conditional-CAS redemption, the lazy-expiry race, and the
 * sweep's verdict-checked event were construction-argument-only. This
 * lane closes the gap:
 *
 *   X1  two parallel redeems of ONE still-issued grant through the REAL
 *       RedeemGrant command → exactly ONE redemption (the conditional
 *       markRedeemed moves the row for exactly one writer; the loser
 *       re-reads the canonical state and surfaces the typed transition
 *       failure), exactly one 'redeemed' event row, both children exit
 *       clean;
 *
 *   X2  the TTL sweep (the ExpireGrantsCommand loop body mirrored over
 *       the real repository seams, carrying the verdict-checked event
 *       discipline) racing a REAL redemption of a TTL-ELAPSED
 *       still-issued grant → exactly ONE outcome (redeemed OR expired,
 *       never both, never neither), and the event log AGREES with the
 *       row: no over-recorded 'expired/ttl_swept' event when the
 *       redemption won (the PM2-DEL-01 pin).
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence. The lane's RED is unobservable in a RED push by
 * design (MysqlConcurrency runs only after Tests passes); the lane's
 * GREEN is its proof (the PM1-REM-01 boundary posture, recorded
 * honestly). The attempt-limit count-then-grant overshoot lane is the
 * OWNER-tolerance decision (an anti-abuse control's race exactness is
 * DEC-register material, not an agent assumption — PM-AUD-02 §2.3's own
 * framing; recorded in the master inventory row).
 *
 * @covers PM2-DEL-01 PM2-DEL-02
 */
final class DeliveryRedeemConcurrencyTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // X1 — two parallel redeems, exactly one redemption
    // ----------------------------------------------------------------

    public function testTwoParallelRedeemsOfOneGrantRedeemExactlyOnce(): void
    {
        [$buyerId, $grantId, $grantRef] = $this->stageBuyerEntitlementAndGrant('+1 hour');

        $redeemA = $this->spawnChild('delivery-redeem', ['userId' => $buyerId, 'grantRef' => $grantRef]);
        $redeemB = $this->spawnChild('delivery-redeem', ['userId' => $buyerId, 'grantRef' => $grantRef]);

        $outA = $this->awaitChild($redeemA, 'redeem A');
        $outB = $this->awaitChild($redeemB, 'redeem B');

        // BOTH writers exit CLEAN — the loser's typed raced failure is the
        // designed outcome, never an unbounded exception.
        $this->assertTrue($outA['ok'] === true, 'redeem A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'redeem B failed: ' . json_encode($outB));

        // Exactly ONE redemption.
        $redeemedCount = (int) array_sum([
            $outA['redeemed'] === true ? 1 : 0,
            $outB['redeemed'] === true ? 1 : 0,
        ]);

        $this->assertSame(1, $redeemedCount, 'Exactly one of the two parallel redeems lands.');

        $row = $this->grantRow($grantId);

        $this->assertSame('redeemed', $row['status'], 'The row reflects THE redemption — never a second one.');
        $this->assertSame(
            1,
            $this->countRows('download_events', ['grant_id' => $grantId, 'result' => 'redeemed']),
            'Exactly one redeemed event for the raced grant.',
        );
    }

    // ----------------------------------------------------------------
    // X2 — the sweep racing a redemption: exactly one outcome, the event
    // log agrees with the row (no over-recorded expired event)
    // ----------------------------------------------------------------

    public function testTheSweepRacingARedemptionHasExactlyOneOutcomeAndTheEventLogAgrees(): void
    {
        // TTL-ELAPSED but still issued: BOTH the sweep's selection window
        // and the redeem's lazy-expiry branch see a movable row.
        [$buyerId, $grantId, $grantRef] = $this->stageBuyerEntitlementAndGrant('-1 minute');

        $redeem = $this->spawnChild('delivery-redeem', ['userId' => $buyerId, 'grantRef' => $grantRef]);
        $sweep  = $this->spawnChild('delivery-sweep', []);

        $outRedeem = $this->awaitChild($redeem, 'X2 redeem');
        $outSweep  = $this->awaitChild($sweep, 'X2 sweep');

        // Both writers exit CLEAN.
        $this->assertTrue($outRedeem['ok'] === true, 'X2 redeem failed: ' . json_encode($outRedeem));
        $this->assertTrue($outSweep['ok'] === true, 'X2 sweep failed: ' . json_encode($outSweep));

        $row = $this->grantRow($grantId);

        // The row's final state names THE single outcome.
        $finalStatus = $row['status'];

        $this->assertContains($finalStatus, ['redeemed', 'expired'], 'The raced grant lands in exactly one of the two outcomes.');

        if ($finalStatus === 'redeemed') {
            // The redemption won: exactly one redeemed event and — the
            // PM2-DEL-01 pin — NO over-recorded expired/ttl_swept event.
            $this->assertSame(
                1,
                $this->countRows('download_events', ['grant_id' => $grantId, 'result' => 'redeemed']),
                'The winning redemption records exactly one event.',
            );
            $this->assertSame(
                0,
                $this->countRows('download_events', ['grant_id' => $grantId, 'result' => 'expired']),
                'PM2-DEL-01: the sweep whose conditional write lost records NO expired event — the event log agrees with the row.',
            );
        } else {
            // The expiry won (the sweep's move OR the redeem's own lazy
            // expiry): exactly one expired event, no redeemed event.
            $this->assertSame(
                1,
                $this->countRows('download_events', ['grant_id' => $grantId, 'result' => 'expired']),
                'The winning expiry records exactly one event.',
            );
            $this->assertSame(
                0,
                $this->countRows('download_events', ['grant_id' => $grantId, 'result' => 'redeemed']),
                'The losing redemption records nothing.',
            );
        }
    }

    // ----------------------------------------------------------------
    // Staging
    // ----------------------------------------------------------------

    /**
     * The FK-complete fulfillment chain: buyer (Shield buyer group —
     * DOWNLOADS_REQUEST for the real command's permission floor), creator,
     * the catalog chain, a paid order + item, the license snapshot +
     * active entitlement, a ready asset version, and one still-ISSUED
     * download grant whose TTL is $expiresAtOffset from now.
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function stageBuyerEntitlementAndGrant(string $expiresAtOffset): array
    {
        $now = date('Y-m-d H:i:s');

        $buyerId   = $this->insertUser();
        $creatorId = $this->insertUser();

        db()->table('auth_groups_users')->insert([
            'user_id'    => $buyerId,
            'group'      => 'buyer',
            'created_at' => $now,
        ]);

        db()->table('font_families')->insert([
            'family_name' => 'Delivery Race Family',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $familyId = (int) db()->insertID();

        $slug = 'deliver-race-' . substr(uniqid('', true), 0, 10);

        db()->table('license_templates')->insert([
            'name'       => 'Delivery Race Desktop',
            'slug'       => 'deliver-race-' . substr(uniqid('', true), 0, 8),
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $templateId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => $slug,
            'display_name'       => 'Delivery Race Font',
            'price_amount_minor' => 2500,
            'currency'           => 'USD',
            'status'             => 'published',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $productId = (int) db()->insertID();

        db()->table('product_license_options')->insert([
            'product_id'          => $productId,
            'license_template_id' => $templateId,
            'price_override'      => null,
            'is_default'          => 1,
            'is_active'           => 1,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
        $optionId = (int) db()->insertID();

        db()->table('orders')->insert([
            'order_number'    => 'FM-' . substr(bin2hex(random_bytes(11)), 0, 22),
            'buyer_id'        => $buyerId,
            'status'          => 'paid',
            'currency'        => 'USD',
            'subtotal_minor'  => 2500,
            'discount_minor'  => 0,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'     => 2500,
            'idempotency_key' => 'deliver-race-' . substr(uniqid('', true), 0, 16),
            'placed_at'       => $now,
            'paid_at'         => $now,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $orderId = (int) db()->insertID();

        $terms = json_encode([
            'template_id'      => $templateId,
            'name'             => 'Delivery Race Desktop',
            'template_version' => 'v1',
        ], JSON_THROW_ON_ERROR);

        db()->table('order_items')->insert([
            'order_id'          => $orderId,
            'product_id'        => $productId,
            'product_slug'      => $slug,
            'product_display_name' => 'Delivery Race Font',
            'creator_id'        => $creatorId,
            'creator_display_name' => 'Delivery Race Creator',
            'license_option_id' => $optionId,
            'license_snapshot'  => $terms,
            'asset_version_id'  => null,
            'unit_price_minor'  => 2500,
            'discount_minor'    => 0,
            'fee_minor'         => 0,
            'total_minor'       => 2500,
            'quantity'          => 1,
            'created_at'        => $now,
        ]);
        $orderItemId = (int) db()->insertID();

        // The asset chain: the redeem's content type + filename read the
        // real asset_versions row (asset FK + uploader FK).
        db()->table('assets')->insert([
            'user_id'     => $creatorId,
            'asset_class' => 'private-master',
            'kind'        => 'font-file',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $assetId = (int) db()->insertID();

        db()->table('asset_versions')->insert([
            'asset_id'    => $assetId,
            'version_no'  => 1,
            // The FROZEN object-key pattern (STR-002, the M03/M07/M08
            // recurring lesson): '<root>/<22 alnum>.<ext>' — hex is a valid
            // subset; counting by eye is how every one of these failed.
            'object_key'  => 'private/' . substr(bin2hex(random_bytes(11)), 0, 22) . '.otf',
            'status'      => 'ready',
            'uploaded_by' => $creatorId,
            'content_type' => 'font/otf',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $assetVersionId = (int) db()->insertID();

        // The entitlement chain: snapshot first (entitlements.license_snapshot_id
        // is NOT nullable), then the active entitlement.
        db()->table('license_snapshots')->insert([
            'order_item_id'      => $orderItemId,
            'license_option_id'  => $optionId,
            'license_template_id' => $templateId,
            'terms_snapshot'     => $terms,
            'currency'           => 'USD',
            'price_minor'        => 2500,
            'template_version'   => 'v1',
            'created_at'         => $now,
        ]);
        $snapshotId = (int) db()->insertID();

        db()->table('entitlements')->insert([
            'buyer_id'           => $buyerId,
            'order_id'           => $orderId,
            'order_item_id'      => $orderItemId,
            'product_id'         => $productId,
            'asset_version_id'   => $assetVersionId,
            'license_snapshot_id' => $snapshotId,
            'status'             => 'active',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $entitlementId = (int) db()->insertID();

        // The raced grant: still issued, TTL per the lane's scenario — the
        // object key rides the same frozen 22-char pattern.
        $grantRef = 'DG-' . substr(bin2hex(random_bytes(16)), 0, 22);
        $objectKey = 'private/' . substr(bin2hex(random_bytes(11)), 0, 22) . '.otf';

        db()->table('download_grants')->insert([
            'grant_ref'       => $grantRef,
            'entitlement_id'  => $entitlementId,
            'buyer_id'        => $buyerId,
            'asset_version_id' => $assetVersionId,
            'object_key'      => $objectKey,
            'delivery_mode'   => 'proxied',
            'url'             => null,
            'status'          => 'issued',
            'attempts'        => 0,
            'expires_at'      => date('Y-m-d H:i:s', strtotime($expiresAtOffset)),
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $grantId = (int) db()->insertID();

        return [$buyerId, $grantId, $grantRef];
    }

    /**
     * @return array<string, mixed>
     */
    private function grantRow(int $grantId): array
    {
        $row = db()->table('download_grants')->where('id', $grantId)->limit(1)->get()->getRowArray();

        $this->assertIsArray($row);

        return $row;
    }

    private function insertUser(): int
    {
        db()->table('users')->insert([
            'username' => 'del-' . substr(uniqid('', true), 0, 23), // 'del-' + 23 max = 26 — the Shield username VARCHAR(30) width (the PM1-REM-01 r1 lesson).
        ]);

        return (int) db()->insertID();
    }
}
