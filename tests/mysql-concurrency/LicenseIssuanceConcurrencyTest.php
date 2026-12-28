<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM2-REM-01 (PM-AUD-02 finding PM2-LIC-01, 2026-12-28): the entitlement
 * issuance had NO real-database concurrency lane — the per-item
 * check-then-insert idempotency makes a racing duplicate (the outbox
 * replay × the manual `spark license:issue-entitlements` retry —
 * claim-with-lease protects event-vs-event ONLY) roll back the WHOLE
 * batch with a raw failure on MySQL. This lane closes the gap:
 *
 *   two parallel issue() calls on ONE paid two-item order through the
 *   REAL command (License\Config\Services::issueEntitlements() — the
 *   real repositories, the real outbox/audit, the real order-status
 *   seam) → exactly TWO entitlements + TWO license_snapshots + TWO
 *   license.entitlement_granted outbox events + exactly ONE fulfillment
 *   marking, BOTH writers exiting clean (the loser translates its
 *   raced duplicate into the skip semantics — the pre-check + the
 *   bounded fresh-boundary restart), never a raw unique-key death.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence. The lane's RED (the loser dying raw on
 * entitlements/license_snapshots UNIQUE(order_item_id)) is unobservable
 * in a RED push by design — the MysqlConcurrency step runs only after
 * Tests passes; the lane's GREEN is its proof (the PM1-REM-01 boundary
 * posture, recorded honestly).
 *
 * @covers PM2-LIC-01
 */
final class LicenseIssuanceConcurrencyTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoParallelIssuancesOnOnePaidOrderGrantExactlyTheItemsCountAndBothExitClean(): void
    {
        [$orderId] = $this->stagePaidTwoItemOrder();

        $issueA = $this->spawnChild('license-issue', ['orderId' => $orderId]);
        $issueB = $this->spawnChild('license-issue', ['orderId' => $orderId]);

        $outA = $this->awaitChild($issueA, 'issuance A');
        $outB = $this->awaitChild($issueB, 'issuance B');

        // BOTH writers exit CLEAN — the loser's raced duplicate is the
        // designed skip, never a raw unique-key failure.
        $this->assertTrue($outA['ok'] === true, 'issuance A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'issuance B failed: ' . json_encode($outB));

        // The winner grants BOTH items — issue() counts entitlements, so a
        // clean two-item grant is 2, never 1 — and the loser replays with 0;
        // granted counts fresh rows only (asserted FIRST so a zero-insert
        // round names the children's own view of the staged order).
        $this->assertSame(
            2,
            (int) array_sum([$outA['granted'], $outB['granted']]),
            'The items count granted across both writers, fresh rows only: ' . json_encode([$outA, $outB]),
        );

        // Exactly one writer grants the batch; the other is the pure replay.
        $this->assertCount(
            1,
            array_filter([$outA['granted'], $outB['granted']], static fn ($granted): bool => $granted > 0),
            'Exactly one writer grants the batch: ' . json_encode([$outA, $outB]),
        );

        // Exactly the items count — never a duplicate, never a lost item.
        $this->assertSame(2, $this->countRows('entitlements', ['order_id' => $orderId]));
        $this->assertSame(2, db()->table('license_snapshots')->countAllResults());

        // One grant event per item, exactly once (invariant 15's outbox
        // discipline under the race: the loser's rolled-back appends never
        // publish, the winner's do).
        $this->assertSame(
            2,
            (int) db()->table('outbox_events')->where('event_name', 'license.entitlement_granted')->countAllResults(),
        );

        // The winner marks the order fulfilled exactly once; the loser
        // replays (granted 0) and skips markFulfilled.
        $this->assertSame(
            1,
            $this->countRows('order_status_histories', ['order_id' => $orderId, 'to_status' => 'fulfilled']),
            'Exactly one fulfillment marking for the raced order.',
        );

        $orderRow = db()->table('orders')->where('id', $orderId)->limit(1)->get()->getRowArray();

        $this->assertSame('fulfilled', $orderRow['status'], 'The paid order lands fulfilled.');
    }

    // ----------------------------------------------------------------
    // Staging
    // ----------------------------------------------------------------

    /**
     * The FK-complete paid-order chain: buyer + creator users, the catalog
     * chain (family/template/product/license option), one PAID order with
     * TWO items whose license_snapshot payloads carry the LIC-002 basis.
     *
     * @return array{0: int}
     */
    private function stagePaidTwoItemOrder(): array
    {
        $now = date('Y-m-d H:i:s');

        $buyerId   = $this->insertUser();
        $creatorId = $this->insertUser();

        db()->table('font_families')->insert([
            'family_name' => 'Issuance Race Family',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $familyId = (int) db()->insertID();

        $slug = 'issue-race-' . substr(uniqid('', true), 0, 10);

        db()->table('license_templates')->insert([
            'name'       => 'Issue Race Desktop',
            'slug'       => 'issue-race-' . substr(uniqid('', true), 0, 8),
            'is_active'  => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $templateId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => $slug,
            'display_name'       => 'Issue Race Font',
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
            'subtotal_minor'  => 5000,
            'discount_minor'  => 0,
            'fee_minor'       => 0,
            'tax_minor'       => 0,
            'total_minor'     => 5000,
            'idempotency_key' => 'issue-race-' . substr(uniqid('', true), 0, 16),
            'placed_at'       => $now,
            'paid_at'         => $now,
            'created_at'      => $now,
            'updated_at'      => $now,
        ]);
        $orderId = (int) db()->insertID();

        $terms = json_encode([
            'template_id'  => $templateId,
            'name'         => 'Issue Race Desktop',
            'template_version' => 'v1',
        ], JSON_THROW_ON_ERROR);

        for ($itemNo = 1; $itemNo <= 2; $itemNo++) {
            db()->table('order_items')->insert([
                'order_id'          => $orderId,
                'product_id'        => $productId,
                'product_slug'      => $slug,
                'product_display_name' => 'Issue Race Font',
                'creator_id'        => $creatorId,
                'creator_display_name' => 'Issue Race Creator',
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
        }

        return [$orderId];
    }

    private function insertUser(): int
    {
        // 'iss-' + 23 (uniqid's max) = 26 chars — the Shield username
        // VARCHAR(30) width (the PM1-REM-01 r1 lesson).
        db()->table('users')->insert([
            'username' => 'iss-' . substr(uniqid('', true), 0, 23),
        ]);

        return (int) db()->insertID();
    }
}
