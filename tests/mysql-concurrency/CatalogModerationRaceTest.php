<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM3-REM-01 (PM-AUD-03 finding PM3-CAT-01, 2026-12-28): the product status
 * machine had NO real-database concurrency lane — every transition is a
 * guard-then-UNCONDITIONAL write whose only floor was an ACCIDENTAL
 * optimistic lock (product_versions UNIQUE(product_id, version)) failing
 * raw. This lane closes the gap on the real engine:
 *
 *   two moderators decide the SAME under_review product in opposite
 *   directions (approve × reject) through the REAL DecideProduct (the
 *   Catalog module's own service factory — real repositories, real
 *   outbox/audit) → exactly ONE decision lands, exactly one version row,
 *   the stale writer answers the TYPED InvalidProductState — never the raw
 *   versions-UNIQUE death and never the default posture's silent
 *   rollback-with-a-success-flash.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*); without it the lane
 * skips — SQLite runs are NOT MySQL concurrency evidence. The lane's RED was
 * observed LOCALLY first (the user-space MySQL 8.4.10) per the 2026-12-28
 * mandate — the PM1/PM2 "unobservable RED" boundary is gone.
 *
 * @covers PM3-CAT-01
 */
final class CatalogModerationRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testOppositeDecisionsRacingOneProductLandExactlyOneAndTheLoserIsTypedRefused(): void
    {
        [$moderatorId, $productId] = $this->stageUnderReviewProduct();

        // Both children hold the same stale read until the peer has read too
        // (HoldingProductRepository) — the race window is deterministic.
        $markerA = $this->marker('decide-a');
        $markerB = $this->marker('decide-b');

        $approve = $this->spawnChild('catalog-decide', ['productId' => $productId, 'userId' => $moderatorId, 'to' => 'approved', 'ownMarker' => $markerA, 'peerMarker' => $markerB]);
        $reject  = $this->spawnChild('catalog-decide', ['productId' => $productId, 'userId' => $moderatorId, 'to' => 'rejected', 'ownMarker' => $markerB, 'peerMarker' => $markerA]);

        $outApprove = $this->awaitChild($approve, 'approve');
        $outReject  = $this->awaitChild($reject, 'reject');

        $this->assertTrue($outApprove['ok'] === true, 'approve child failed: ' . json_encode($outApprove));
        $this->assertTrue($outReject['ok'] === true, 'reject child failed: ' . json_encode($outReject));

        $decided = array_filter([$outApprove, $outReject], static fn (array $out): bool => $out['decided'] === true);

        $this->assertCount(1, $decided, 'Exactly one decision lands; the stale writer is the typed refusal: ' . json_encode([$outApprove, $outReject]));

        $refused = array_values(array_filter([$outApprove, $outReject], static fn (array $out): bool => $out['decided'] !== true))[0];
        $this->assertTrue(($refused['raced'] ?? false) === true, 'The loser answers the typed refusal, never a raw failure nor the silent rollback-with-success: ' . json_encode($refused));

        $row = db()->table('products')->select('status, version')->where('id', $productId)->limit(1)->get()->getRowArray();

        $this->assertContains($row['status'], ['approved', 'rejected']);
        $this->assertSame(2, (int) $row['version'], 'One decision, one version bump.');
        $this->assertSame(1, $this->countRows('product_versions', ['product_id' => $productId]), 'Exactly one version row is appended.');
    }

    /**
     * A moderator (Shield 'moderator' group → MODERATION_PRODUCTS_DECIDE) and
     * one under_review product (version 1, no version rows yet).
     *
     * @return array{0: int, 1: int}
     */
    private function stageUnderReviewProduct(): array
    {
        $now = date('Y-m-d H:i:s');

        $moderatorId = $this->insertUser('mod');
        $creatorId   = $this->insertUser('cre');

        db()->table('auth_groups_users')->insert([
            'user_id'    => $moderatorId,
            'group'      => 'moderator',
            'created_at' => $now,
        ]);

        db()->table('font_families')->insert([
            'family_name' => 'Moderation Race Family',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => 'moderation-race-' . substr(bin2hex(random_bytes(6)), 0, 12),
            'display_name'       => 'Moderation Race Product',
            'price_amount_minor' => 2500,
            'currency'           => 'USD',
            'status'             => 'under_review',
            'created_at'         => $now,
            'updated_at'         => $now,
        ]);
        $productId = (int) db()->insertID();

        return [$moderatorId, $productId];
    }

    private function insertUser(string $prefix): int
    {
        // $prefix + 23 (uniqid's max) ≤ 26 chars — the Shield username
        // VARCHAR(30) width (the PM1-REM-01 r1 lesson).
        db()->table('users')->insert([
            'username' => $prefix . '-' . substr(uniqid('', true), 0, 23),
        ]);

        return (int) db()->insertID();
    }
}
