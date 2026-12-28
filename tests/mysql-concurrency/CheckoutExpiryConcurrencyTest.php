<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * PM1-REM-01 (PM-AUD-01 finding PM1-COV-01(a), 2026-12-28): the
 * checkout session-expiry sweep had NO real-database concurrency lane —
 * the conditional updateStatus makes a double-transition impossible BY
 * CONSTRUCTION, but the "expiry sweep × concurrent confirm" claim had
 * no proving lane. This lane closes the gap:
 *
 *   X1  two concurrent expiry sweeps over the same expired INITIATED
 *       session → exactly ONE move (one child's conditional write
 *       affects the row; the other gets the 0-rows skip) — the
 *       two-writer CAS discipline on the real InnoDB row lock;
 *
 *   X2  an expiry sweep racing a REAL ConfirmCheckout (the full money
 *       machine: live re-pricing over the real Catalog seams, guarded
 *       placement, payment initiation on the fake-provider gateway,
 *       conditional session move) → exactly ONE winner of the
 *       initiated transition: the session lands in 'confirmed' (with
 *       exactly one order + one payment attempt + order_id set) OR in
 *       'abandoned' (order_id never set; at most one order row — the
 *       documented stranded-order case the Order module's own
 *       order:expire machine closes). Never both, never neither, and
 *       no unbounded exception on either side (the loser surfaces the
 *       typed transition failure).
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers PM1-COV-01
 */
final class CheckoutExpiryConcurrencyTest extends MysqlConcurrencyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // X1 — two concurrent sweeps, exactly one move
    // ----------------------------------------------------------------

    public function testTwoConcurrentExpirySweepsMoveTheExpiredSessionExactlyOnce(): void
    {
        $buyerId = $this->insertUser();
        $sessionId = $this->stageSession($buyerId, 'initiated', '[]');

        $sweepA = $this->spawnChild('checkout-expire', []);
        $sweepB = $this->spawnChild('checkout-expire', []);

        $outA = $this->awaitChild($sweepA, 'X1 sweep A');
        $outB = $this->awaitChild($sweepB, 'X1 sweep B');

        $this->assertTrue($outA['ok'] === true, 'X1 sweep A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'X1 sweep B failed: ' . json_encode($outB));

        $this->assertSame(
            1,
            (int) $outA['moved'] + (int) $outB['moved'],
            'Exactly ONE of the two concurrent sweeps moves the row.',
        );

        $row = $this->sessionRow($sessionId);

        $this->assertSame('abandoned', $row['status'], 'The raced session lands abandoned — exactly once.');
        $this->assertNull($row['order_id'], 'An abandoned session never carries an order id.');
    }

    // ----------------------------------------------------------------
    // X2 — expiry sweep racing a real confirm: exactly one winner
    // ----------------------------------------------------------------

    public function testAnExpirySweepRacingARealConfirmHasExactlyOneWinner(): void
    {
        [$buyerId, $sessionId, $sessionRef] = $this->stageBuyerCatalogAndExpiringSession();

        $confirm = $this->spawnChild('checkout-confirm', [
            'userId'     => $buyerId,
            'sessionRef' => $sessionRef,
        ]);

        $sweep = $this->spawnChild('checkout-expire', []);

        $outConfirm = $this->awaitChild($confirm, 'X2 confirm');
        $outSweep   = $this->awaitChild($sweep, 'X2 sweep');

        // Both writers exit CLEANLY — the loser's typed transition failure
        // is the designed outcome, never an unbounded exception.
        $this->assertTrue($outConfirm['ok'] === true, 'X2 confirm child failed: ' . json_encode($outConfirm));
        $this->assertTrue($outSweep['ok'] === true, 'X2 sweep child failed: ' . json_encode($outSweep));

        // Exactly ONE winner of the initiated transition.
        $winners = [$outConfirm['confirmed'] === true, (int) $outSweep['moved'] >= 1];

        $this->assertSame(1, count(array_keys($winners, true)), 'Exactly one writer moves the session off initiated.');

        $row = $this->sessionRow($sessionId);

        if ($outConfirm['confirmed'] === true) {
            // The confirm won: the session is confirmed with its order and
            // payment attempt — the full money machine landed coherently.
            $this->assertSame('confirmed', $row['status']);
            $this->assertNotNull($row['order_id'], 'The confirmed session carries its order id.');

            $this->assertSame(1, db()->table('orders')->where('buyer_id', $buyerId)->countAllResults());
            $this->assertSame(
                1,
                db()->table('payment_attempts')->where('order_id', $row['order_id'])->countAllResults(),
                'The confirm\'s payment attempt exists for the confirmed session\'s order.',
            );
        } else {
            // The sweep won: the session is abandoned, its order id never
            // set. At most one order row may exist — the documented
            // stranded-order case (a confirm that lost AFTER placement:
            // the Order module's order:expire machine closes it).
            $this->assertSame('abandoned', $row['status']);
            $this->assertNull($row['order_id'], 'The abandoned session never carries an order id.');

            $this->assertLessThanOrEqual(
                1,
                db()->table('orders')->where('buyer_id', $buyerId)->countAllResults(),
                'At most one order row for the raced buyer.',
            );
        }
    }

    // ----------------------------------------------------------------
    // Staging
    // ----------------------------------------------------------------

    /**
     * Stage the buyer, the Shield buyer group (CHECKOUT_EXECUTE for the
     * real confirm command's permission floor), the FK-complete catalog
     * chain, and an expiring INITIATED session whose snapshot carries
     * one live re-priceable item.
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private function stageBuyerCatalogAndExpiringSession(): array
    {
        $now = date('Y-m-d H:i:s');

        $buyerId    = $this->insertUser();
        $creatorId  = $this->insertUser();

        db()->table('auth_groups_users')->insert([
            'user_id'    => $buyerId,
            'group'      => 'buyer',
            'created_at' => $now,
        ]);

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

        $sessionRef = 'CO-' . substr(bin2hex(random_bytes(16)), 0, 22);

        $snapshot = json_encode([
            'items' => [
                [
                    'product_id' => $productId,
                    'option_id'   => $optionId,
                    'quantity'    => 1,
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $sessionId = $this->stageSession($buyerId, 'initiated', $snapshot, [
            'session_ref'    => $sessionRef,
            'idempotency_key' => 'conc-x2-' . substr(uniqid('', true), 0, 16),
            'subtotal_minor' => 2500,
            'total_minor'    => 2500,
        ]);

        return [$buyerId, $sessionId, $sessionRef];
    }

    /**
     * Stage one checkout session (expired by default — the sweep's
     * selection window).
     *
     * @param array<string, mixed> $overrides
     */
    private function stageSession(int $buyerId, string $status, string $snapshotJson, array $overrides = []): int
    {
        db()->table('checkout_sessions')->insert(array_merge([
            'session_ref'    => 'CO-' . substr(bin2hex(random_bytes(16)), 0, 22),
            'buyer_id'       => $buyerId,
            'cart_snapshot'  => $snapshotJson,
            'currency'       => 'USD',
            'subtotal_minor' => 0,
            'discount_minor' => 0,
            'fee_minor'      => 0,
            'tax_minor'      => 0,
            'total_minor'    => 0,
            'status'         => $status,
            'idempotency_key' => 'conc-x1-' . substr(uniqid('', true), 0, 16),
            'expires_at'     => date('Y-m-d H:i:s', time() - 3600),
            'created_at'     => date('Y-m-d H:i:s', time() - 7200),
            'updated_at'     => date('Y-m-d H:i:s', time() - 7200),
        ], $overrides));

        return (int) db()->insertID();
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionRow(int $sessionId): array
    {
        $row = db()->table('checkout_sessions')->where('id', $sessionId)->limit(1)->get()->getRowArray();

        $this->assertIsArray($row);

        return $row;
    }

    private function insertUser(): int
    {
        db()->table('users')->insert([
            'username' => 'conc-chk-' . substr(uniqid('', true), 0, 25),
        ]);

        return (int) db()->insertID();
    }
}
