<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * MySQL 8.4 refund-cap + operation-identity concurrency evidence (F-04
 * financial P0 wave; P1-RF-02 financial P1 follow-up Batch B) — executed
 * against the REAL migrated MySQL schema with INDEPENDENT child processes
 * (one CI4 boot + one MySQL connection each) driving the REAL commands
 * (ProcessRefund / ProcessWebhook), never mocks, never SQLite.
 *
 * Scenarios:
 *
 *   R1  two concurrent refund operations with amounts whose SUM exceeds
 *       the captured payment (3000 + 3000 > 4500): exactly ONE
 *       reserves+settles; the other is refused inside the serialized
 *       boundary — the cap can never be exceeded under concurrency;
 *
 *   R2  two concurrent refunds whose combined total EQUALS the captured
 *       payment (2500 + 2000 == 4500): both succeed;
 *
 *   R3′ P1-RF-02 — the refund webhook arrives BEFORE the manual
 *       operation's synchronous provider response is persisted: the
 *       child HOLDS mid-provider-call (reservation committed, settle
 *       not yet run) while the webhook correlates EXACTLY by refundRef
 *       and closes the SAME reservation. One refund row, one provider
 *       movement identity, one committed refund event, one reservation
 *       amount — the manual settle no-ops;
 *
 *   R4′ P1-RF-02 — two DISTINCT same-amount operations raced open at
 *       once: distinct operation keys (children report the
 *       refundRef-derived providerRequestIds they actually carried), a
 *       webhook identifying operation A converges ONLY onto A — the
 *       same-amount sibling B is never converged onto.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers F-04 PAY-002 PAY-007 P1-RF-02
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

        // P1-RF-02: the two operations carried DISTINCT provider keys
        // (derived from their distinct refundRefs — the R2 amounts differ
        // here too, but the key never involved the amount anyway).
        $this->assertNotSame($outA['refundRef'], $outB['refundRef']);
        $this->assertNotSame($outA['providerRequestId'], $outB['providerRequestId'], 'Distinct operations carry distinct operation keys.');
        $this->assertSame('refund-' . $outA['refundRef'], $outA['providerRequestId'], 'The key is the documented refundRef derivation.');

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
    // R3′ (P1-RF-02) — webhook BEFORE the manual provider response
    // ----------------------------------------------------------------

    public function testARefundWebhookBeforeTheProviderResponseConvergesByExactIdentity(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R3P-00000000001');

        // The manual refund (2500) HOLDS mid-provider-call: the reservation
        // is durably committed and the row still open while the webhook
        // child races in — the exact webhook-before-response window.
        $hold = $this->marker('r3-provider-hold');

        $manual = $this->spawnChild('refund', [
            'orderId'           => $orderId,
            'amountMinor'       => 2500,
            'providerRefundId'  => 'RFK-R3-M',
            'actorId'           => $buyerId,
            'providerHoldMarker' => $hold,
            'providerHoldMs'    => 1500,
        ]);

        $this->awaitMarker($hold, 'the manual refund child holding mid-provider-call');

        // The parent reads the OPEN reservation's refundRef (the operation
        // identity the webhook must correlate by — never its amount).
        $row = db()->table('refunds')
            ->select('refund_ref')
            ->where('payment_transaction_id', $txnId)
            ->where('status', 'requested')
            ->orderBy('id', 'ASC')
            ->limit(1)
            ->get()
            ->getRowArray();

        $this->assertNotNull($row, 'The manual reservation is committed and open while the provider call is in flight.');
        $manualRefundRef = (string) $row['refund_ref'];

        // The provider's refund_processed webhook confirming the SAME
        // movement (provider refund id matches the manual's scripted one),
        // carrying the operation's OWN refundRef + the original capture.
        $webhook = $this->spawnChild('webhook', [
            'providerEventId'  => 'evt-R3P-1',
            'providerRefundId' => 'RFK-R3-M',
            'refundRef'        => $manualRefundRef,
            'providerCaptureId' => 'ftxn-RX',
            'eventKind'        => 'refund_processed',
            'orderReference'  => $orderNumber,
            'amountMinor'     => 2500,
            'currency'        => 'USD',
        ]);

        $outManual  = $this->awaitChild($manual, 'R3′ manual refund');
        $outWebhook = $this->awaitChild($webhook, 'R3′ refund webhook');

        $this->assertTrue($outManual['ok'] === true, 'R3′ manual failed: ' . json_encode($outManual));
        $this->assertTrue($outWebhook['ok'] === true, 'R3′ webhook failed: ' . json_encode($outWebhook));
        $this->assertTrue($outWebhook['processed'] === true, 'The webhook converged (exact identity): ' . json_encode($outWebhook));

        // ONE refund row — the reservation the webhook closed; the manual
        // settle no-ops onto it (status equality short-circuit).
        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults(), 'One refund row through the whole race.');

        $refund = db()->table('refunds')
            ->select('refund_ref, status, provider_refund_id, processed_at')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertSame($manualRefundRef, (string) $refund['refund_ref'], 'The row IS the manual reservation.');
        $this->assertSame('processed', (string) $refund['status']);
        $this->assertSame('RFK-R3-M', (string) $refund['provider_refund_id'], 'One provider movement identity — the webhook-recorded one.');

        // ONE committed refund event; ONE reservation amount; the cap held.
        $events = (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults();
        $this->assertSame(1, $events, 'Exactly one committed refund event — no duplicate from the race.');

        $reserved = (int) db()->table('refunds')
            ->select('COALESCE(SUM(amount_minor), 0) AS total')
            ->where('payment_transaction_id', $txnId)
            ->where('status !=', 'rejected')
            ->get()
            ->getRowArray()['total'];

        $this->assertSame(2500, $reserved, 'One reservation amount — never double-booked.');

        // No unmatched case fired: the correlation was exact.
        $unmatched = (int) db()->table('audit_logs')->where('action', 'payment.refund_unmatched')->countAllResults();
        $this->assertSame(0, $unmatched, 'The exact correlation never lands in the unmatched arm.');
    }

    // ----------------------------------------------------------------
    // R4′ (P1-RF-02) — two distinct same-amount operations cannot
    // converge onto one another
    // ----------------------------------------------------------------

    public function testTwoDistinctSameAmountOperationsStayDistinctUnderTheWebhookRace(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R4P-00000000001');

        // BOTH operations open at once (2000 + 2000 fits the 4500 cap),
        // each holding mid-provider-call so the webhook races while both
        // reservations stand open — THE ambiguous same-amount window.
        $holdA = $this->marker('r4-provider-hold-a');
        $holdB = $this->marker('r4-provider-hold-b');

        $a = $this->spawnChild('refund', [
            'orderId'           => $orderId,
            'amountMinor'       => 2000,
            'providerRefundId'  => 'RFK-R4-A',
            'actorId'           => $buyerId,
            'providerHoldMarker' => $holdA,
            'providerHoldMs'    => 1800,
        ]);
        $b = $this->spawnChild('refund', [
            'orderId'           => $orderId,
            'amountMinor'       => 2000,
            'providerRefundId'  => 'RFK-R4-B',
            'actorId'           => $buyerId,
            'providerHoldMarker' => $holdB,
            'providerHoldMs'    => 1800,
        ]);

        $this->awaitMarker($holdA, 'refund A holding mid-provider-call');
        $this->awaitMarker($holdB, 'refund B holding mid-provider-call');

        // Both same-amount reservations stand open — the P1-RF-02 defect
        // window. The webhook identifies ONE of them (the FIRST by id);
        // the historical amount-based selection had no way to tell them
        // apart.
        $rows = db()->table('refunds')
            ->select('id, refund_ref')
            ->where('payment_transaction_id', $txnId)
            ->where('status', 'requested')
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $this->assertCount(2, $rows, 'Both same-amount operations are open at once — the ambiguous window.');

        $target = (string) $rows[0]['refund_ref'];
        $sibling = (string) $rows[1]['refund_ref'];

        $webhook = $this->spawnChild('webhook', [
            'providerEventId'  => 'evt-R4P-1',
            'providerRefundId' => 'M-R4-WEBHOOK',
            'refundRef'        => $target,
            'providerCaptureId' => 'ftxn-RX',
            'eventKind'        => 'refund_processed',
            'orderReference'  => $orderNumber,
            'amountMinor'     => 2000,
            'currency'        => 'USD',
        ]);

        $outA = $this->awaitChild($a, 'R4′ refund A');
        $outB = $this->awaitChild($b, 'R4′ refund B');
        $outW = $this->awaitChild($webhook, 'R4′ refund webhook');

        $this->assertSame('processed', $outA['status'], 'R4′ refund A: ' . json_encode($outA));
        $this->assertSame('processed', $outB['status'], 'R4′ refund B: ' . json_encode($outB));
        $this->assertTrue($outW['processed'] === true, 'The webhook converged onto the operation it identified: ' . json_encode($outW));

        // Distinct operations, distinct keys — derived from distinct
        // refundRefs, never from the shared amount/capture.
        $this->assertNotSame($outA['refundRef'], $outB['refundRef']);
        $this->assertSame('refund-' . $outA['refundRef'], $outA['providerRequestId']);
        $this->assertSame('refund-' . $outB['refundRef'], $outB['providerRequestId']);
        $this->assertNotSame($outA['providerRequestId'], $outB['providerRequestId'], 'Two same-amount operations NEVER share a provider key.');

        // The webhook closed EXACTLY the operation it identified; the
        // same-amount sibling kept its OWN movement from its own settle.
        $byRef = [];

        foreach (db()->table('refunds')->select('refund_ref, status, provider_refund_id')->where('payment_transaction_id', $txnId)->get()->getResultArray() as $row) {
            $byRef[(string) $row['refund_ref']] = $row;
        }

        // CI-feedback fix (run 51520126983): the sibling's expected
        // movement is derived from the CHILD OUTPUTS (each child echoes
        // its own reservation refundRef), NOT from the row order — the
        // two children RACE for reservation-row insert order, so the
        // second row by id ASC is not necessarily child B's.
        $movementByRef = [
            (string) $outA['refundRef'] => 'RFK-R4-A',
            (string) $outB['refundRef'] => 'RFK-R4-B',
        ];

        $this->assertCount(2, $byRef);
        $this->assertSame('processed', (string) $byRef[$target]['status'], 'The identified operation is closed.');
        $this->assertSame('M-R4-WEBHOOK', (string) $byRef[$target]['provider_refund_id'], 'The webhook movement lands on the operation it identified — never the sibling.');
        $this->assertSame('processed', (string) $byRef[$sibling]['status']);
        $this->assertSame(
            $movementByRef[$sibling],
            (string) $byRef[$sibling]['provider_refund_id'],
            'The sibling keeps its own movement — no cross-convergence.',
        );

        // Cap held; two events; no unmatched case.
        $reserved = (int) db()->table('refunds')
            ->select('COALESCE(SUM(amount_minor), 0) AS total')
            ->where('payment_transaction_id', $txnId)
            ->where('status !=', 'rejected')
            ->get()
            ->getRowArray()['total'];

        $this->assertSame(4000, $reserved, 'Both reservations stand — the cap invariant held through the race.');

        $events = (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults();
        $this->assertSame(2, $events, 'One refund event per operation — exactly two.');

        $unmatched = (int) db()->table('audit_logs')->where('action', 'payment.refund_unmatched')->countAllResults();
        $this->assertSame(0, $unmatched);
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
