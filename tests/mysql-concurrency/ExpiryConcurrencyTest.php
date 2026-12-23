<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * MySQL 8.4 order-expiry vs payment-capture concurrency evidence
 * (F-02, financial P0 wave): the expiry sweep and the payment
 * settlement serialize against the SAME canonical order/attempt state —
 * executed against the REAL migrated MySQL schema with INDEPENDENT child
 * processes (one CI4 boot + one MySQL connection each) driving the REAL
 * application commands — never mocks, never SQLite.
 *
 * Scenarios:
 *
 *   E1  expiry pre-won: the order is ALREADY expired when the
 *       settlement lands — the capture records the verified transaction
 *       + the durable payment_late_recoveries case; the order stays
 *       expired; NO payment.succeeded outbox event; NO order.paid
 *       history row (the money is never a normal successful payment);
 *
 *   E2  simultaneous race: the expire child (markExpired +
 *       ExpireAttempts) and the settle child run against the same
 *       order/attempt at the same time — exactly ONE of the two
 *       outcomes survives: (paid: one history row, no recovery case) OR
 *       (expired: the recovery case exists, no payment.succeeded
 *       event). No deadlock, no partial state, no both-and;
 *
 *   E3  settlement holds the attempt-row lock mid-transaction while the
 *       expiry sweep runs concurrently: the sweep's markExpired waits
 *       on the order row lock, then resolves as the guard-refused skip
 *       (order already paid); the attempt expiry closes as the
 *       succeeded-attempt no-op — no terminal-state regression.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers F-02
 */
final class ExpiryConcurrencyTest extends MysqlConcurrencyTestCase
{
    private const AMOUNT = 4500;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // E1 — expiry pre-won: late capture -> durable recovery
    // ----------------------------------------------------------------

    public function testSettlementAgainstAnExpiredOrderLandsInTheRecoveryCase(): void
    {
        [$orderId, $orderNumber, $attemptId] = $this->stageOrderAndAttempt('FM-CONC-E1-000000000001', 'PAYID-E1');

        // The sweep already won before the capture landed.
        db()->table('orders')->where('id', $orderId)->update(['status' => 'expired']);

        $child = $this->spawnChild('settle', [
            'attemptId'      => $attemptId,
            'providerTxnId' => 'CAPTURE-E1',
            'providerEventId' => 'recon-PAYID-E1',
        ]);

        $out = $this->awaitChild($child, 'E1 settle');

        $this->assertTrue($out['ok'] === true, 'E1 settle child failed: ' . json_encode($out));
        $this->assertSame('late_recovery', $out['status'], 'The settlement outcome is LATE_RECOVERY, never committed.');

        // The durable recovery case exists and is idempotent.
        $this->assertSame(
            1,
            db()->table('payment_late_recoveries')->where('provider_txn_id', 'CAPTURE-E1')->countAllResults(),
            'Exactly one durable recovery case for the provider movement.',
        );

        // NEVER a normal settlement.
        $this->assertSame('expired', db()->table('orders')->where('id', $orderId)->get()->getRowArray()['status']);

        $paidHistory = db()->table('order_status_histories')
            ->where('order_id', $orderId)
            ->where('to_status', 'paid')
            ->countAllResults();
        $this->assertSame(0, $paidHistory, 'An expired order never gains a paid history row.');

        $succeededEvents = db()->table('outbox_events')
            ->where('event_name', 'payment.succeeded')
            ->where('payload', 'LIKE', '%' . $orderNumber . '%')
            ->countAllResults();
        $this->assertSame(0, $succeededEvents, 'No payment.succeeded event for an ineligible order.');
    }

    // ----------------------------------------------------------------
    // E2 — the simultaneous expiry/settlement race
    // ----------------------------------------------------------------

    public function testSimultaneousExpiryAndSettlementResolveToExactlyOneOutcome(): void
    {
        [$orderId, $orderNumber, $attemptId] = $this->stageOrderAndAttempt('FM-CONC-E2-000000000001', 'PAYID-E2');

        $expire = $this->spawnChild('expire', ['orderId' => $orderId]);
        $settle = $this->spawnChild('settle', [
            'attemptId'       => $attemptId,
            'providerTxnId'   => 'CAPTURE-E2',
            'providerEventId' => 'recon-PAYID-E2',
        ]);

        $outExpire = $this->awaitChild($expire, 'E2 expire');
        $outSettle = $this->awaitChild($settle, 'E2 settle');

        $this->assertTrue($outExpire['ok'] === true, 'E2 expire child failed: ' . json_encode($outExpire));
        $this->assertTrue($outSettle['ok'] === true, 'E2 settle child failed: ' . json_encode($outSettle));

        $order = db()->table('orders')->where('id', $orderId)->get()->getRowArray();
        $status = (string) $order['status'];

        if ($status === 'paid') {
            // The settlement won the window: normal pipeline, exactly one
            // paid history row, no recovery case.
            $this->assertTrue($outExpire['expired'] === false, 'The sweep must have lost the window (guard refused).');

            $paidHistory = db()->table('order_status_histories')
                ->where('order_id', $orderId)
                ->where('to_status', 'paid')
                ->countAllResults();
            $this->assertSame(1, $paidHistory, 'Exactly one paid transition.');
            $this->assertSame(0, db()->table('payment_late_recoveries')->where('order_id', $orderId)->countAllResults());
        } else {
            // The sweep won: the capture landed against an expired order —
            // the durable recovery case, never a normal settlement.
            $this->assertSame('expired', $status, 'The only two race outcomes are paid|expired.');

            $recovery = db()->table('payment_late_recoveries')->where('order_id', $orderId)->countAllResults();
            $this->assertSame(1, $recovery, 'The late capture is anchored by exactly one durable recovery case.');

            $paidHistory = db()->table('order_status_histories')
                ->where('order_id', $orderId)
                ->where('to_status', 'paid')
                ->countAllResults();
            $this->assertSame(0, $paidHistory, 'An expired order never gains a paid history row.');
        }
    }

    // ----------------------------------------------------------------
    // E3 — the settlement holds the attempt-row lock while the sweep runs
    // ----------------------------------------------------------------

    public function testExpirySweepAgainstAnInFlightSettlementResolvesAsTheGuardSkip(): void
    {
        [$orderId, $orderNumber, $attemptId] = $this->stageOrderAndAttempt('FM-CONC-E3-000000000001', 'PAYID-E3');

        $holdMarker = $this->marker('e3-hold');

        $settle = $this->spawnChild('settle', [
            'attemptId'       => $attemptId,
            'providerTxnId'   => 'CAPTURE-E3',
            'providerEventId' => 'recon-PAYID-E3',
            'holdMarker'      => $holdMarker,
            'holdMs'          => 1500,
        ]);

        // Wait until the settlement observably holds the attempt-row lock
        // mid-transaction (after markPaid's order write), then race the
        // sweep against it on a second connection.
        $this->awaitMarker($holdMarker, 'E3 settlement hold', $settle);

        $expire = $this->spawnChild('expire', ['orderId' => $orderId]);

        $outSettle = $this->awaitChild($settle, 'E3 settle');
        $outExpire = $this->awaitChild($expire, 'E3 expire');

        $this->assertTrue($outSettle['ok'] === true, 'E3 settle child failed: ' . json_encode($outSettle));
        $this->assertSame('committed', $outSettle['status']);
        $this->assertTrue($outExpire['ok'] === true, 'E3 expire child failed: ' . json_encode($outExpire));
        $this->assertFalse($outExpire['expired'], 'The sweep lost the window (the settlement had already paid the order).');

        $order = db()->table('orders')->where('id', $orderId)->get()->getRowArray();

        $this->assertSame('paid', $order['status']);
        $this->assertSame(0, db()->table('payment_late_recoveries')->where('order_id', $orderId)->countAllResults());

        $paidHistory = db()->table('order_status_histories')
            ->where('order_id', $orderId)
            ->where('to_status', 'paid')
            ->countAllResults();
        $this->assertSame(1, $paidHistory);
    }

    // ----------------------------------------------------------------
    // Staging (mirrors SettlementConcurrencyTest's helpers)
    // ----------------------------------------------------------------

    /**
     * @return array{int, string, int}
     */
    private function stageOrderAndAttempt(string $orderNumber, string $providerReference): array
    {
        $buyerId  = $this->insertUser();
        $orderId  = $this->insertOrder($buyerId, $orderNumber);
        $attemptId = $this->insertAttempt($orderId, $providerReference);

        return [$orderId, $orderNumber, $attemptId];
    }

    private function insertUser(): int
    {
        db()->table('users')->insert([
            'username' => 'conc-' . substr(uniqid('', true), 0, 25),
        ]);

        return (int) db()->insertID();
    }

    private function insertOrder(int $buyerId, string $orderNumber): int
    {
        db()->table('orders')->insert([
            'order_number'     => $orderNumber,
            'buyer_id'         => $buyerId,
            'status'           => 'pending_payment',
            'currency'         => 'USD',
            'subtotal_minor'   => self::AMOUNT,
            'total_minor'      => self::AMOUNT,
            'idempotency_key'  => 'conc-' . uniqid('', true),
            'created_at'        => date('Y-m-d H:i:s'),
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
            'status'            => 'redirected',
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
}
