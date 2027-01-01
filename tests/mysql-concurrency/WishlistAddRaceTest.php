<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Modules\Engagement\Domain\Exceptions\DuplicateWishlistItem;
use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM-RIDER-03 (PM-AUD-04 PM4-COV-01 f, 2027-01-01): the real-engine race
 * lane for wishlist_items UNIQUE(wishlist_id, product_id) — the
 * ReviewSubmitRaceTest instrument. Two AddWishlistItem for ONE
 * (wishlist, product) pass the advisory pre-check together (the hold
 * sits on findItem's FREE answer) → exactly one item row, one
 * engagement.wishlist_item_added audit row, and the loser answers the
 * typed DuplicateWishlistItem.
 *
 * ENV-GATED like the whole lane family.
 *
 * @covers PM4-COV-01
 */
final class WishlistAddRaceTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoRacingAddsForOneWishlistProductLandOneRowAndTheLoserIsTyped(): void
    {
        [$ownerId, $wishlistId] = $this->stageWishlist();
        $productId = 81001;
        $this->stageFkProduct($productId);

        $markerA = $this->marker('wishlist-add-a');
        $markerB = $this->marker('wishlist-add-b');

        $first  = $this->spawnChild('engagement-add-wishlist', ['wishlistId' => $wishlistId, 'productId' => $productId, 'userId' => $ownerId, 'ownMarker' => $markerA, 'peerMarker' => $markerB]);
        $second = $this->spawnChild('engagement-add-wishlist', ['wishlistId' => $wishlistId, 'productId' => $productId, 'userId' => $ownerId, 'ownMarker' => $markerB, 'peerMarker' => $markerA]);

        $outFirst  = $this->awaitChild($first, 'first');
        $outSecond = $this->awaitChild($second, 'second');

        $this->assertTrue($outFirst['ok'] === true, 'first child failed: ' . json_encode($outFirst));
        $this->assertTrue($outSecond['ok'] === true, 'second child failed: ' . json_encode($outSecond));

        $added = array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['added'] === true);

        $this->assertCount(1, $added, 'Exactly one add lands; the loser is the typed refusal: ' . json_encode([$outFirst, $outSecond]));

        $refused = array_values(array_filter([$outFirst, $outSecond], static fn (array $out): bool => $out['added'] !== true))[0];

        $this->assertTrue(($refused['raced'] ?? false) === true, 'The loser answers the typed refusal, never a raw 1062 nor a phantom id: ' . json_encode($refused));
        $this->assertSame(DuplicateWishlistItem::class, $refused['class'] ?? null);

        $this->assertSame(1, $this->countRows('wishlist_items', ['wishlist_id' => $wishlistId, 'product_id' => $productId]), 'The UNIQUE anchor holds: one item row.');
        $this->assertSame(1, db()->table('audit_logs')->where('action', 'engagement.wishlist_item_added')->countAllResults(), 'One audit row for the one landed add.');
    }

    /**
     * The item row's FK parent: wishlist_items.product_id is FK-bound to
     * products — the anchor lane stages the real row (the command's
     * published-product floor still rides the child's fake; the FK is a
     * database constraint the fake cannot satisfy).
     */
    private function stageFkProduct(int $productId): void
    {
        $now = date('Y-m-d H:i:s');

        db()->table('font_families')->insert([
            'family_name' => 'Wishlist Race Family',
            'created_at'  => $now,
            'updated_at' => $now,
        ]);
        $familyId = (int) db()->insertID();

        db()->table('products')->insert([
            'id'               => $productId,
            'creator_id'       => $this->insertUser('wlpc'),
            'font_family_id'   => $familyId,
            'slug'             => 'wishlist-race-product',
            'display_name'     => 'Wishlist Race Product',
            'status'           => 'published',
            'published_at'     => $now,
            'created_at'       => $now,
            'updated_at'       => $now,
        ]);
    }

    /**
     * @return list{int, int} [ownerId, wishlistId]
     */
    private function stageWishlist(): array
    {
        $now = date('Y-m-d H:i:s');

        $ownerId = $this->insertUser('wlw');

        db()->table('wishlists')->insert([
            'owner_id'   => $ownerId,
            'name'       => 'Race Lane Wishlist',
            'visibility' => 'private',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $wishlistId = (int) db()->insertID();

        return [$ownerId, $wishlistId];
    }

    /**
     * $prefix + 23 (uniqid's max) ≤ 26 chars — the Shield username
     * VARCHAR(30) width (the PM1-REM-01 r1 lesson).
     */
    private function insertUser(string $prefix): int
    {
        db()->table('users')->insert([
            'username' => $prefix . '-' . substr(uniqid('', true), 0, 23),
        ]);

        return (int) db()->insertID();
    }
}
