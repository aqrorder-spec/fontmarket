<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM1-REM-01 (PM-AUD-01 finding PM1-ORD-01, 2026-12-28): the placement
 * idempotency check is check-then-insert — two concurrent placements of
 * the SAME idempotency key can both miss the pre-check and both INSERT;
 * the second dies on UNIQUE(idempotency_key) with a raw database
 * exception (correctness protected — never a second order — but the
 * buyer sees a generic failure instead of the graceful replay). The
 * remediation translates the duplicate-key violation into the same
 * replay read the pre-check would have produced.
 *
 * Lane (against the REAL migrated MySQL 8.4 schema with INDEPENDENT
 * child processes — one CI4 boot + one MySQL connection each — driving
 * the REAL PlaceOrder command through the frozen seam; never mocks,
 * never SQLite): two parallel placements of the SAME idempotency key →
 *
 *   - exactly ONE orders row (the UNIQUE constraint floor, now proven
 *     rather than assumed);
 *   - BOTH children succeed with a valid OrderCreationResult — exactly
 *     one fresh creation (replayed=false) and at least one graceful
 *     replay (replayed=true), both reporting the SAME order id/number;
 *   - exactly ONE placement history row and exactly ONE OrderCreated
 *     outbox event (the losing writer's translation replays the read —
 *     it never re-runs the placement's side effects);
 *   - no unbounded exception anywhere (RED on the old code: the losing
 *     child dies with the raw DatabaseException).
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers PM1-ORD-01
 */
final class OrderPlacementConcurrencyTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    public function testTwoParallelPlacementsOfTheSameIdempotencyKeyProduceExactlyOneOrderAndTwoValidResults(): void
    {
        [$buyerId, $productId, $optionId, $slug] = $this->stageCatalog();

        $key = 'conc-place-' . substr(uniqid('', true), 0, 16);

        $args = [
            'buyerId'              => $buyerId,
            'idempotencyKey'       => $key,
            'productId'            => $productId,
            'productSlug'          => $slug,
            'productDisplayName'  => 'Conc Font',
            'creatorId'            => $this->creatorId,
            'creatorDisplayName'  => 'Conc Foundry',
            'licenseOptionId'      => $optionId,
            'licenseSnapshot'     => ['template_name' => 'Conc Desktop', 'template_id' => $this->templateId],
            'unitPriceMinor'       => 2500,
            'quantity'             => 1,
        ];

        $childA = $this->spawnChild('place-order', $args);
        $childB = $this->spawnChild('place-order', $args);

        $outA = $this->awaitChild($childA, 'place A');
        $outB = $this->awaitChild($childB, 'place B');

        // Both writers get a VALID result — never an unbounded exception.
        $this->assertTrue($outA['ok'] === true, 'place A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'place B failed: ' . json_encode($outB));

        // Exactly ONE order row for the raced key.
        $orderRows = db()->table('orders')->where('idempotency_key', $key)->get()->getResultArray();

        $this->assertCount(1, $orderRows, 'Exactly ONE order row for the raced idempotency key.');
        $orderId = (int) $orderRows[0]['id'];

        // Exactly one fresh creation; at least one graceful replay; the
        // SAME order identity on both results.
        $fresh = [$outA['replayed'] === false, $outB['replayed'] === false];

        $this->assertSame(1, count(array_keys($fresh, true)), 'Exactly one fresh placement.');
        $this->assertSame($orderId, (int) $outA['orderId']);
        $this->assertSame($orderId, (int) $outB['orderId']);
        $this->assertSame($outA['orderNumber'], $outB['orderNumber']);
        $this->assertSame('pending_payment', (string) $orderRows[0]['status']);

        // The losing writer's replay re-runs NOTHING: one history row,
        // one OrderCreated outbox event for the whole race. The outbox's
        // aggregate_id IS the order id (the payload carries order_id, not
        // the public order number — run 52322739941's CI feedback).
        $this->assertSame(1, db()->table('order_status_histories')->where('order_id', $orderId)->countAllResults());

        $createdEvents = db()->table('outbox_events')
            ->where('event_name', 'order.created')
            ->where('aggregate_id', (string) $orderId)
            ->countAllResults();

        $this->assertSame(1, $createdEvents, 'Exactly one order.created outbox event for the race.');

        // The placed snapshot itself: one item line, money columns intact.
        $items = db()->table('order_items')->where('order_id', $orderId)->get()->getResultArray();

        $this->assertCount(1, $items);
        $this->assertSame(2500, (int) $items[0]['unit_price_minor']);
    }

    // ----------------------------------------------------------------
    // Staging (FK-complete catalog chain; the placement writes orders +
    // order_items + history + outbox + audit on the real schema)
    // ----------------------------------------------------------------

    private int $creatorId = 0;

    private int $templateId = 0;

    /**
     * @return array{0: int, 1: int, 2: int, 3: string}
     */
    private function stageCatalog(): array
    {
        $now = date('Y-m-d H:i:s');

        $buyerId    = $this->insertUser();
        $this->creatorId = $this->insertUser();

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
        $this->templateId = (int) db()->insertID();

        $slug = 'conc-font-' . substr(uniqid('', true), 0, 10);

        db()->table('products')->insert([
            'creator_id'         => $this->creatorId,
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
            'license_template_id' => $this->templateId,
            'price_override'      => null,
            'is_default'          => 1,
            'is_active'           => 1,
            'created_at'          => $now,
            'updated_at'          => $now,
        ]);
        $optionId = (int) db()->insertID();

        return [$buyerId, $productId, $optionId, $slug];
    }

    private function insertUser(): int
    {
        db()->table('users')->insert([
            'username' => 'conc-' . substr(uniqid('', true), 0, 25),
        ]);

        return (int) db()->insertID();
    }
}
