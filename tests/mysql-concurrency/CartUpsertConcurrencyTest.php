<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM1-REM-01 (PM-AUD-01 finding PM1-CART-01, 2026-12-28): the cart item
 * quantity upsert is a stale-read read-modify-write — two parallel adds of
 * the same (cart, product, license option) triple both read the pre-race
 * state, one merge is LOST (or the second first-add dies on the triple
 * UNIQUE with a raw duplicate-key exception the buyer sees as a generic
 * failure). The remediation reshapes upsertQuantity as a transaction-wrapped
 * conditional merge: the statement-atomic UPDATE (quantity = LEAST(quantity
 * + :d, :cap)) closes the lost-update; the duplicate-key catch + retry
 * closes the first-add collision.
 *
 * Lanes (against the REAL migrated MySQL 8.4 schema with INDEPENDENT
 * child processes — one CI4 boot + one MySQL connection each — driving
 * the REAL AddItemToCart command through the real Catalog seams; never
 * mocks, never SQLite):
 *
 *   C1  two parallel adds of the same triple (30 + 30): exactly ONE row,
 *       quantity = the MERGED 60, both children succeed, no exception
 *       surfaced (RED on the old code: the second child's insert dies
 *       on the triple UNIQUE with the raw DatabaseException);
 *
 *   C2  the same race at the cap (60 + 60): exactly ONE row,
 *       quantity saturates at CartRules::QUANTITY_MAX (99) — the merge
 *       semantics survive the race.
 *
 * The cart row is PRE-CREATED by the parent: the lane's raced surface is
 * the ITEM upsert (the finding). The lazy first-cart creation carries the
 * same fail-closed UNIQUE class (carts.user_id) — recorded as a NOTE in
 * the batch closure, deliberately out of this lane's scope.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers PM1-CART-01
 */
final class CartUpsertConcurrencyTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // C1 — the lost-update merge race
    // ----------------------------------------------------------------

    public function testTwoParallelAddsOfTheSameTripleMergeToExactlyOneRow(): void
    {
        [$userId, $cartId, $productId, $optionId, $slug] = $this->stageCartWithCatalog();

        $childA = $this->spawnChild('cart-add', [
            'userId'          => $userId,
            'productSlug'     => $slug,
            'licenseOptionId' => $optionId,
            'quantity'        => 30,
        ]);

        $childB = $this->spawnChild('cart-add', [
            'userId'          => $userId,
            'productSlug'     => $slug,
            'licenseOptionId' => $optionId,
            'quantity'        => 30,
        ]);

        $outA = $this->awaitChild($childA, 'C1 add A');
        $outB = $this->awaitChild($childB, 'C1 add B');

        $this->assertTrue($outA['ok'] === true, 'C1 add A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'C1 add B failed: ' . json_encode($outB));

        $rows = db()->table('cart_items')->where('cart_id', $cartId)->get()->getResultArray();

        $this->assertCount(1, $rows, 'Exactly ONE row for the raced triple (the UNIQUE merge key).');
        $this->assertSame(60, (int) $rows[0]['quantity'], 'The parallel 30+30 adds merge to 60 — no lost update.');
        $this->assertSame($productId, (int) $rows[0]['product_id']);
        $this->assertSame($optionId, (int) $rows[0]['license_option_id']);
    }

    // ----------------------------------------------------------------
    // C2 — the same race at the cap
    // ----------------------------------------------------------------

    public function testTheMergedQuantitySaturatesAtTheCapUnderTheRace(): void
    {
        [$userId, $cartId, , $optionId, $slug] = $this->stageCartWithCatalog();

        $childA = $this->spawnChild('cart-add', [
            'userId'          => $userId,
            'productSlug'     => $slug,
            'licenseOptionId' => $optionId,
            'quantity'        => 60,
        ]);

        $childB = $this->spawnChild('cart-add', [
            'userId'          => $userId,
            'productSlug'     => $slug,
            'licenseOptionId' => $optionId,
            'quantity'        => 60,
        ]);

        $outA = $this->awaitChild($childA, 'C2 add A');
        $outB = $this->awaitChild($childB, 'C2 add B');

        $this->assertTrue($outA['ok'] === true, 'C2 add A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'C2 add B failed: ' . json_encode($outB));

        $rows = db()->table('cart_items')->where('cart_id', $cartId)->get()->getResultArray();

        $this->assertCount(1, $rows);
        $this->assertSame(99, (int) $rows[0]['quantity'], 'The raced 60+60 merge saturates at QUANTITY_MAX (99).');
    }

    // ----------------------------------------------------------------
    // Staging (FK-complete catalog + pre-created cart)
    // ----------------------------------------------------------------

    /**
     * Stage the buyer, the creator, the full catalog chain (font family,
     * license template, published product, active option) and the
     * buyer's cart — the lane races the ITEM upsert, not the lazy cart
     * creation.
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: string}
     */
    private function stageCartWithCatalog(): array
    {
        $now = date('Y-m-d H:i:s');

        $userId    = $this->insertUser();
        $creatorId = $this->insertUser();

        db()->table('font_families')->insert([
            'family_name' => 'Conc Family',
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
        $familyId = (int) db()->insertID();

        db()->table('license_templates')->insert([
            'name'        => 'Conc Desktop',
            'slug'        => 'conc-desktop-' . substr(uniqid('', true), 0, 8),
            'is_active'   => 1,
            'created_at'  => $now,
            'updated_at' => $now,
        ]);
        $templateId = (int) db()->insertID();

        $slug = 'conc-font-' . substr(uniqid('', true), 0, 10);

        db()->table('products')->insert([
            'creator_id'         => $creatorId,
            'font_family_id'     => $familyId,
            'slug'               => $slug,
            'display_name'       => 'Conc Font',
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

        db()->table('carts')->insert([
            'user_id'    => $userId,
            'currency'  => 'USD',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $cartId = (int) db()->insertID();

        return [$userId, $cartId, $productId, $optionId, $slug];
    }

    private function insertUser(): int
    {
        db()->table('users')->insert([
            'username' => 'conc-cart-' . substr(uniqid('', true), 0, 25),
        ]);

        return (int) db()->insertID();
    }
}
