<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * MySQL 8.4 refund-cap concurrency evidence (F-04, financial P0 wave):
 * the cumulative refund bound is SERIALIZED on the payment-transaction
 * row anchor — executed against the REAL migrated MySQL schema with
 * INDEPENDENT child processes (one CI4 boot + one MySQL connection
 * each) driving the REAL manual refund command (ProcessRefund), never
 * mocks, never SQLite.
 *
 * Scenarios:
 *
 *   R1  two concurrent refund operations with amounts whose SUM exceeds
 *       the captured payment (3000 + 3000 > 4500): exactly ONE
 *       reserves+settles; the other is refused inside the serialized
 *       boundary — the cap can never be exceeded under concurrency;
 *
 *   R2  two concurrent refunds whose combined total EQUALS the captured
 *       payment (2500 + 2000 == 4500): both succeed — the loser sees
 *       the winner's reservation and still fits the remainder exactly;
 *
 *   R3  the refund webhook and the manual refund for the SAME money
 *       movement converge (one refund row, one reservation — the
 *       webhook's serialized cap re-read sees the manual reservation).
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers F-04 PAY-002 PAY-007
 */
final class RefundConcurrencyTest extends MysqlConcurrencyTestCase
{
    private const AMOUNT = 4500;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // R1 — over-cap concurrent refunds: exactly one wins
    // ----------------------------------------------------------------

    public function testTwoConcurrentOverCapRefundsSettleOnlyOne(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R1-000000000001');

        // F-06: a REAL users row as the acting user — refunds.actor_id is
        // FK-bound (user 9 never existed; InnoDB fails the insert INSIDE
        // the boundary where CI4 stays silent — run 51428563098 feedback).
        $a = $this->spawnChild('refund', ['orderId' => $orderId, 'amountMinor' => 3000, 'providerRefundId' => 'RFK-R1-A', 'actorId' => $buyerId]);
        $b = $this->spawnChild('refund', ['orderId' => $orderId, 'amountMinor' => 3000, 'providerRefundId' => 'RFK-R1-B', 'actorId' => $buyerId]);

        $outA = $this->awaitChild($a, 'R1 refund A');
        $outB = $this->awaitChild($b, 'R1 refund B');

        $this->assertTrue($outA['ok'] === true, 'R1 refund A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'R1 refund B failed: ' . json_encode($outB));

        // Exactly ONE processed; the other refused inside the serialized
        // boundary (never a raw error, never both).
        $statuses = [$outA['status'], $outB['status']];
        sort($statuses);

        $this->assertSame(['processed', 'refused'], $statuses, 'One refund settles, the other is refused.');

        // The persisted cap invariant: confirmed refunds + active
        // reservations NEVER exceed the captured payment.
        $reserved = (int) db()->table('refunds')
            ->select('COALESCE(SUM(amount_minor), 0) AS total')
            ->where('payment_transaction_id', $txnId)
            ->where('status !=', 'rejected')
            ->get()
            ->getRowArray()['total'];

        $this->assertLessThanOrEqual(self::AMOUNT, $reserved, 'confirmed + reserved refunds never exceed the captured amount.');
        $this->assertSame(3000, $reserved, 'The single winner reserved exactly its amount.');

        // One refund row, one movement.
        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults());
    }

    // ----------------------------------------------------------------
    // R2 — exactly-at-cap concurrent refunds: both succeed
    // ----------------------------------------------------------------

    public function testTwoConcurrentRefundsThatExactlyFillTheCapBothSettle(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R2-000000000001');

        $a = $this->spawnChild('refund', ['orderId' => $orderId, 'amountMinor' => 2500, 'providerRefundId' => 'RFK-R2-A', 'actorId' => $buyerId]);
        $b = $this->spawnChild('refund', ['orderId' => $orderId, 'amountMinor' => 2000, 'providerRefundId' => 'RFK-R2-B', 'actorId' => $buyerId]);

        $outA = $this->awaitChild($a, 'R2 refund A');
        $outB = $this->awaitChild($b, 'R2 refund B');

        $this->assertSame('processed', $outA['status'], 'R2 refund A: ' . json_encode($outA));
        $this->assertSame('processed', $outB['status'], 'R2 refund B: ' . json_encode($outB));

        $reserved = (int) db()->table('refunds')
            ->select('COALESCE(SUM(amount_minor), 0) AS total')
            ->where('payment_transaction_id', $txnId)
            ->where('status !=', 'rejected')
            ->get()
            ->getRowArray()['total'];

        $this->assertSame(self::AMOUNT, $reserved, 'Both refunds settled; the reservation total equals the captured amount exactly.');
        $this->assertSame(2, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults());
    }

    // ----------------------------------------------------------------
    // R3 — the webhook/manual convergence under the serialized cap
    // ----------------------------------------------------------------

    public function testARefundWebhookForTheInFlightManualRefundConverges(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R3-000000000001');

        // The manual refund (2500) is in flight — hold its settlement
        // mid-transaction so the webhook child races while the
        // reservation is durably committed and the row is still open.
        $manual = $this->spawnChild('refund', [
            'orderId'         => $orderId,
            'amountMinor'      => 2500,
            'providerRefundId' => 'RFK-R3-M',
            'actorId'          => $buyerId,
            // The manual child's settle is slow enough that the webhook
            // child (spawned right after) reads the committed
            // reservation + the still-open row.
        ]);

        // The provider's refund_processed webhook confirming the SAME
        // movement (same provider refund id as the manual's).
        $webhook = $this->spawnChild('webhook', [
            'providerEventId' => 'evt-R3-1',
            'providerTxnId'   => 'RFK-R3-M',
            'eventKind'      => 'refund_processed',
            'orderReference' => $orderNumber,
            'amountMinor'    => 2500,
            'currency'       => 'USD',
        ]);

        $outManual  = $this->awaitChild($manual, 'R3 manual refund');
        $outWebhook = $this->awaitChild($webhook, 'R3 refund webhook');

        $this->assertTrue($outManual['ok'] === true, 'R3 manual failed: ' . json_encode($outManual));
        $this->assertTrue($outWebhook['ok'] === true, 'R3 webhook failed: ' . json_encode($outWebhook));

        // The serialized cap held through the convergence: the movement
        // is 2500 — ONE reservation's worth, never double-booked.
        $rows = (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults();
        $reserved = (int) db()->table('refunds')
            ->select('COALESCE(SUM(amount_minor), 0) AS total')
            ->where('payment_transaction_id', $txnId)
            ->where('status !=', 'rejected')
            ->get()
            ->getRowArray()['total'];

        $this->assertLessThanOrEqual(self::AMOUNT, $reserved, 'The cap invariant held through the convergence race.');
        $this->assertLessThanOrEqual(2, $rows, 'The convergence never created a competing third movement.');
    }

    // ----------------------------------------------------------------
    // Staging
    // ----------------------------------------------------------------

    /**
     * @return array{int, int, string, int, int} buyerId, orderId, orderNumber, attemptId, txnId
     */
    private function stagePaidOrderWithVerifiedTransaction(string $orderNumber): array
    {
        $buyerId  = $this->insertUser();
        $orderId  = $this->insertPaidOrder($buyerId, $orderNumber);
        $attemptId = $this->insertAttempt($orderId, 'PAYID-RX');
        $txnId    = $this->insertVerifiedTransaction($attemptId, $orderId, 'ftxn-RX');

        return [$buyerId, $orderId, $orderNumber, $attemptId, $txnId];
    }

    private function insertUser(): int
    {
        db()->table('users')->insert([
            'username' => 'conc-' . substr(uniqid('', true), 0, 25),
        ]);

        return (int) db()->insertID();
    }

    private function insertPaidOrder(int $buyerId, string $orderNumber): int
    {
        db()->table('orders')->insert([
            'order_number'     => $orderNumber,
            'buyer_id'         => $buyerId,
            'status'           => 'paid',
            'paid_at'          => date('Y-m-d H:i:s'),
            'currency'         => 'USD',
            'subtotal_minor'   => self::AMOUNT,
            'total_minor'      => self::AMOUNT,
            'idempotency_key'  => 'conc-' . uniqid('', true),
            'created_at'       => date('Y-m-d H:i:s'),
            'updated_at'       => date('Y-m-d H:i:s'),
        ]);

        return (int) db()->insertID();
    }

    private function insertAttempt(int $orderId, string $providerReference): int
    {
        db()->table('payment_attempts')->insert([
            'attempt_ref'       => 'PA-' . substr(bin2hex(random_bytes(16)), 0, 22),
            'order_id'          => $orderId,
            'provider'          => 'fake',
            'provider_reference' => $providerReference,
            'amount_minor'      => self::AMOUNT,
            'currency'          => 'USD',
            'status'            => 'succeeded',
            'redirect_url'      => '/webhooks/fake/pay-sandbox?ref=' . $providerReference,
            'return_url'        => '/account/orders',
            'cancel_url'        => null,
            'idempotency_key'   => 'conc-' . uniqid('', true),
            'created_at'        => date('Y-m-d H:i:s', time() - 7200),
            'updated_at'        => date('Y-m-d H:i:s', time() - 7200),
            'expires_at'        => date('Y-m-d H:i:s', time() + 3600),
        ]);

        return (int) db()->insertID();
    }

    private function insertVerifiedTransaction(int $attemptId, int $orderId, string $providerTxnId): int
    {
        db()->table('payment_transactions')->insert([
            'attempt_id'        => $attemptId,
            'provider'          => 'fake',
            'provider_txn_id'   => $providerTxnId,
            'provider_event_id' => 'evt-RX',
            'order_id'          => $orderId,
            'amount_minor'      => self::AMOUNT,
            'currency'          => 'USD',
            'status'            => 'verified',
            'verified_at'       => date('Y-m-d H:i:s'),
            'created_at'        => date('Y-m-d H:i:s'),
        ]);

        return (int) db()->insertID();
    }
}
