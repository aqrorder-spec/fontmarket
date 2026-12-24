<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * MySQL 8.4 initial-attempt lease-ownership concurrency evidence
 * (P2-RR-07 — financial P2 follow-up, 2026-12-25; docs/plans/
 * 2026-12-25-financial-p2-rr07-rr09-remediation.md; ADR-0036) — the
 * M-R1…M-R4 races the follow-up instruction §2.5 mandates, executed
 * against the REAL migrated MySQL schema with INDEPENDENT child
 * processes (one CI4 boot + one MySQL connection each) driving the
 * REAL commands (ProcessRefund / RetryRefundOperation / ProcessWebhook),
 * never mocks, never SQLite.
 *
 * The initial ProcessRefund provider attempt now shares the retry
 * lane's LOCAL ownership contract: the reservation AND its initial
 * lease identity commit inside the ONE reservation boundary.
 *
 * Scenarios:
 *
 *   M-R1  initial request vs retry — Worker A starts ProcessRefund and
 *         HOLDS inside provider I/O after its initial lease committed.
 *         Worker B invokes the retry for the SAME refundRef: B must
 *         answer typed already-in-progress with ZERO provider I/O
 *         (null journal), never a second provider call; one row, one
 *         movement, attempt counter unmoved by the refused claim.
 *
 *   M-R2  initial request vs webhook — a webhook finalizes the
 *         operation while A is blocked in provider I/O. After A
 *         resumes, canonical finalization answers the committed view
 *         WITHOUT a second order mutation, outbox event, or terminal
 *         audit; the initial lease is released exactly once by the
 *         converging terminal commit.
 *
 *   M-R3  expired initial lease / reclaimed retry — the initial lease
 *         expires, B reclaims with a fresh token and holds mid-call;
 *         A returns late: A is FENCED (typed stale claim) and must not
 *         mutate B's lease, refund status, movement identity, order,
 *         audit, or outbox; B converges once.
 *
 *   M-R4  ambiguous response and same-key recovery — A's response is
 *         lost (transport failure: lease CAS-released, reservation
 *         open, write-once anchor frozen). A later retry reuses the
 *         SAME request key inside the documented window and recovers
 *         the SAME deterministic movement: one row, one movement, one
 *         committed refund event, unchanged first-request anchor.
 *
 * ENV-GATED like the whole lane (FONTMARKET_MYSQL_*; CI's mysql:8.4
 * service); without it the lane skips — SQLite runs are NOT MySQL
 * concurrency evidence.
 *
 * @covers PAY-007 P2-RR-07
 */
final class RefundInitialLeaseConcurrencyTest extends MysqlConcurrencyTestCase
{
    private const AMOUNT = 4500;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // M-R1 — initial request vs retry: one local owner
    // ----------------------------------------------------------------

    public function testAnInitialAttemptInFlightAdmitsNoRetryProviderCall(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-MR1-00000000001');

        // Worker A: the REAL initial ProcessRefund, holding inside the
        // scripted provider call AFTER the reservation + initial lease
        // committed.
        $hold = $this->marker('mr1-provider-hold');

        $a = $this->spawnChild('refund', [
            'orderId'            => $orderId,
            'amountMinor'        => 2500,
            'providerRefundId'   => 'RFK-MR1-A',
            'actorId'            => $buyerId,
            'providerHoldMarker' => $hold,
            'providerHoldMs'     => 3000,
        ]);

        $this->awaitMarker($hold, 'M-R1 initial attempt A holding mid-provider-call');

        // The committed reservation carries its LIVE initial lease — the
        // RR-07 ownership contract, visible on the row.
        $row = db()->table('refunds')
            ->select('refund_ref, retry_lease_token, retry_lease_expires_at, first_provider_request_at, retry_attempts')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($row, 'The initial reservation is committed while the provider call is in flight.');
        $refundRef = (string) $row['refund_ref'];
        $this->assertNotNull($row['retry_lease_token'], 'The initial lease is committed with the reservation (never an unowned phase).');
        $this->assertSame(1, (int) $row['retry_attempts'], 'The initial attempt counts as attempt 1.');
        $this->assertGreaterThan(date('Y-m-d H:i:s'), (string) $row['retry_lease_expires_at'], 'The initial lease is LIVE for the retry lane to observe.');
        $frozenAnchor = (string) $row['first_provider_request_at'];

        // Worker B: the REAL retry for the SAME operation while A holds.
        $b = $this->spawnChild('retry-refund', [
            'refundRef'     => $refundRef,
            'gatewayStatus' => 'processed',
        ]);

        $outB = $this->awaitChild($b, 'M-R1 retry worker B');
        $outA = $this->awaitChild($a, 'M-R1 initial attempt A');

        $this->assertTrue($outA['ok'] === true, 'M-R1 initial attempt A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'M-R1 retry worker B failed: ' . json_encode($outB));

        // B: typed already-in-progress with NO provider call (null journal).
        $this->assertSame('already-in-progress', (string) $outB['outcome'], 'The retry answers typed already-in-progress against the live initial lease.');
        $this->assertNull($outB['providerRequestId'], 'The retry worker issued NO provider call — the initial attempt owns the operation.');

        // A: the initial attempt converges through the same key.
        $this->assertSame('processed', (string) $outA['status']);
        $this->assertSame('refund-' . $refundRef, (string) $outA['providerRequestId'], 'The initial attempt carried the deterministic operation key.');

        // One row, one movement, one committed refund event; the refused
        // claim never advanced the attempt counter.
        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults(), 'One refund row through the whole race.');

        $after = db()->table('refunds')
            ->select('status, provider_refund_id, retry_attempts, first_provider_request_at, retry_lease_token')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertSame('processed', (string) $after['status']);
        $this->assertSame('RFK-MR1-A', (string) $after['provider_refund_id'], 'One provider movement identity.');
        $this->assertSame(1, (int) $after['retry_attempts'], 'The refused retry claim advanced nothing (no provider I/O, no attempt write).');
        $this->assertSame($frozenAnchor, (string) $after['first_provider_request_at'], 'The write-once first-request anchor is unchanged end-to-end.');
        $this->assertNull($after['retry_lease_token'], 'The terminal settlement released the initial lease exactly once.');

        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'Exactly one committed refund event.');
    }

    // ----------------------------------------------------------------
    // M-R2 — initial request vs webhook: the late initial settle is a no-op
    // ----------------------------------------------------------------

    public function testAWebhookConvergingWhileTheInitialAttemptIsInFlightLeavesOneCommittedOutcome(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-MR2-00000000001');

        $hold = $this->marker('mr2-provider-hold');

        $a = $this->spawnChild('refund', [
            'orderId'            => $orderId,
            'amountMinor'        => 2500,
            'providerRefundId'   => 'RFK-MR2-A',
            'actorId'            => $buyerId,
            'providerHoldMarker' => $hold,
            'providerHoldMs'     => 2500,
        ]);

        $this->awaitMarker($hold, 'M-R2 initial attempt A holding mid-provider-call');

        $row = db()->table('refunds')
            ->select('refund_ref, retry_lease_token, first_provider_request_at')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($row, 'The initial reservation is committed while the provider call is in flight.');
        $refundRef    = (string) $row['refund_ref'];
        $frozenAnchor = (string) $row['first_provider_request_at'];
        $this->assertNotNull($row['retry_lease_token'], 'The initial lease is live while the provider call is in flight.');

        // The converging webhook: the refund_processed event with the
        // operation's OWN refundRef + the original capture — independent
        // of the retry lease (the webhook lane carries no lease token).
        $webhook = $this->spawnChild('webhook', [
            'providerEventId'  => 'evt-MR2-1',
            'providerRefundId' => 'RFK-MR2-A',
            'refundRef'        => $refundRef,
            'providerCaptureId' => 'ftxn-RX',
            'eventKind'        => 'refund_processed',
            'orderReference'   => $orderNumber,
            'amountMinor'      => 2500,
            'currency'         => 'USD',
        ]);

        $outA    = $this->awaitChild($a, 'M-R2 late initial worker A');
        $outHook = $this->awaitChild($webhook, 'M-R2 converging webhook');

        $this->assertTrue($outA['ok'] === true, 'M-R2 late initial worker A failed: ' . json_encode($outA));
        $this->assertTrue($outHook['ok'] === true, 'M-R2 webhook failed: ' . json_encode($outHook));
        $this->assertTrue($outHook['processed'] === true, 'The webhook converged the open reservation: ' . json_encode($outHook));

        // A resumed AFTER the terminal commit: the canonical finalization
        // answers the COMMITTED view — no fenced crash, no second effect.
        $this->assertSame('processed', (string) $outA['status'], 'The late initial settle answers the committed no-op view.');

        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults(), 'One refund row through the whole race.');

        $after = db()->table('refunds')
            ->select('refund_ref, status, provider_refund_id, retry_lease_token, first_provider_request_at')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertSame($refundRef, (string) $after['refund_ref']);
        $this->assertSame('processed', (string) $after['status']);
        $this->assertSame('RFK-MR2-A', (string) $after['provider_refund_id'], 'One provider movement identity.');
        $this->assertNull($after['retry_lease_token'], 'The terminal commit released the initial lease — the late worker cleared nothing (its token was already gone).');
        $this->assertSame($frozenAnchor, (string) $after['first_provider_request_at'], 'The write-once first-request anchor is unchanged.');

        // ONE committed refund event, ONE terminal audit, ONE order mutation.
        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'Exactly one committed refund event — no duplicate from the late worker.');
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'finance.refund_processed')->countAllResults(), 'Exactly one terminal audit row.');
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'finance.refund_requested')->countAllResults(), 'Exactly one reservation audit row.');

        $order = db()->table('orders')->select('status')->where('id', $orderId)->get()->getRowArray();
        $this->assertSame('partially_refunded', (string) $order['status'], 'One order mutation (2500 of 4500).');
    }

    // ----------------------------------------------------------------
    // M-R3 — expired initial lease, reclaimed by a newer worker: the
    // late initial worker is fenced with zero mutation
    // ----------------------------------------------------------------

    public function testAnExpiredInitialLeaseReclaimedByARetryWorkerFencesTheLateInitialWorker(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-MR3-00000000001');

        // A: the initial attempt, holding mid-provider-call (3000 ms).
        $hold = $this->marker('mr3-provider-hold');

        $a = $this->spawnChild('refund', [
            'orderId'            => $orderId,
            'amountMinor'        => 2500,
            'providerRefundId'   => 'RFK-MR3-A',
            'actorId'            => $buyerId,
            'providerHoldMarker' => $hold,
            'providerHoldMs'     => 3000,
        ]);

        $this->awaitMarker($hold, 'M-R3 initial attempt A holding mid-provider-call');

        $original = db()->table('refunds')
            ->select('id, refund_ref, retry_lease_token, first_provider_request_at, retry_attempts')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($original, 'The initial reservation is committed with its initial lease.');
        $refundRef      = (string) $original['refund_ref'];
        $initialToken   = (string) $original['retry_lease_token'];
        $frozenAnchor   = (string) $original['first_provider_request_at'];

        // The initial lease EXPIRES (the reclaim boundary — an expired
        // lease is reclaimable with a FRESH token; it is never proof the
        // original provider call did not happen).
        db()->table('refunds')
            ->where('id', (int) $original['id'])
            ->update(['retry_lease_expires_at' => '2000-01-01 00:00:00']);

        // B: the retry worker reclaims with its own fresh token and HOLDS
        // mid-ITS-own provider call (6000 ms) so A returns while B is
        // still the live owner of the OPEN row.
        $bHold = $this->marker('mr3-retry-hold');

        $b = $this->spawnChild('retry-refund', [
            'refundRef'          => $refundRef,
            'gatewayStatus'     => 'processed',
            'providerHoldMarker' => $bHold,
            'providerHoldMs'     => 6000,
            'policy'             => 'paypal',
        ]);

        $this->awaitMarker($bHold, 'M-R3 retry worker B holding mid-provider-call after the reclaim');

        $reclaimed = db()->table('refunds')
            ->select('retry_lease_token, retry_attempts, status')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($reclaimed['retry_lease_token'], 'B\'s fresh claim owns the open row.');
        $this->assertNotSame($initialToken, (string) $reclaimed['retry_lease_token'], 'The reclaim wrote a FRESH token, never a reuse of A\'s expired lease.');
        $this->assertSame(2, (int) $reclaimed['retry_attempts'], 'The retry claim advanced the attempt counter once.');
        $bToken = (string) $reclaimed['retry_lease_token'];

        // A returns LATE: the fenced settle must mutate NOTHING.
        $outA = $this->awaitChild($a, 'M-R3 fenced late initial worker A');

        $this->assertTrue($outA['ok'] === true, 'M-R3 late initial worker A failed: ' . json_encode($outA));
        $this->assertSame('requested', (string) $outA['status'], 'The fenced late worker answers the honest open state — never a fabricated terminal, never a crash.');

        $afterA = db()->table('refunds')
            ->select('retry_lease_token, retry_attempts, status, provider_refund_id, first_provider_request_at')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertSame($bToken, (string) $afterA['retry_lease_token'], 'A never released, overwrote, or cleared B\'s lease.');
        $this->assertSame(2, (int) $afterA['retry_attempts'], 'A wrote nothing to the attempt metadata.');
        $this->assertSame('requested', (string) $afterA['status'], 'A never mutated the refund status.');
        $this->assertNull($afterA['provider_refund_id'], 'A never recorded its movement onto the open row.');
        $this->assertSame($frozenAnchor, (string) $afterA['first_provider_request_at'], 'The write-once anchor survived the fenced settle.');

        // No order mutation / outbox / terminal audit from the fenced worker.
        $this->assertSame(0, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'No outbox event before the real owner converges.');
        $this->assertSame(0, (int) db()->table('audit_logs')->where('action', 'finance.refund_processed')->countAllResults(), 'No terminal audit from the fenced worker.');
        $this->assertSame('paid', (string) db()->table('orders')->select('status')->where('id', $orderId)->get()->getRowArray()['status'], 'No order mutation from the fenced worker.');

        // B converges exactly once, under its own token.
        $outB = $this->awaitChild($b, 'M-R3 retry worker B');

        $this->assertTrue($outB['ok'] === true, 'M-R3 retry worker B failed: ' . json_encode($outB));
        $this->assertSame('processed', (string) $outB['status'], 'The live owner converges the operation.');
        $this->assertSame('refund-' . $refundRef, (string) $outB['providerRequestId'], 'B carried the same deterministic operation key.');

        $final = db()->table('refunds')
            ->select('status, provider_refund_id, retry_lease_token, first_provider_request_at, retry_attempts')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertSame('processed', (string) $final['status']);
        $this->assertNotNull($final['provider_refund_id'], 'One provider movement identity recorded (B\'s).');
        $this->assertNull($final['retry_lease_token'], 'The terminal commit released B\'s lease exactly once.');
        $this->assertSame($frozenAnchor, (string) $final['first_provider_request_at'], 'The write-once first-request anchor is unchanged end-to-end.');
        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'Exactly one committed refund event — from the live owner only.');
    }

    // ----------------------------------------------------------------
    // M-R4 — ambiguous initial response and same-key recovery
    // ----------------------------------------------------------------

    public function testALostInitialResponseKeepsOneReservationAndTheSameKeyReplayRecovers(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-MR4-00000000001');

        // A: the initial attempt whose provider response is LOST (the
        // transport failure posture — the provider-side movement may or
        // may not exist).
        $a = $this->spawnChild('refund', [
            'orderId'     => $orderId,
            'amountMinor' => 2500,
            'actorId'     => $buyerId,
            'failRefund'  => true,
        ]);

        $outA = $this->awaitChild($a, 'M-R4 initial attempt A (lost response)');

        $this->assertTrue($outA['ok'] === false, 'The lost response surfaces as the ambiguous transport failure.');
        $this->assertSame('unavailable', (string) $outA['status']);

        $row = db()->table('refunds')
            ->select('refund_ref, retry_lease_token, first_provider_request_at, retry_attempts, status')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($row, 'The reservation stays OPEN after the lost response.');
        $refundRef    = (string) $row['refund_ref'];
        $frozenAnchor = (string) $row['first_provider_request_at'];
        $initialKey   = (string) $outA['providerRequestId'];

        $this->assertSame('refund-' . $refundRef, $initialKey, 'The failed initial attempt carried the deterministic operation key.');
        $this->assertNull($row['retry_lease_token'], 'The ambiguous failure released ONLY the attempt\'s own lease (token-guarded CAS) — the retry lane may claim.');
        $this->assertSame('requested', (string) $row['status'], 'The ambiguous outcome is never a terminal guess.');
        $this->assertSame(1, (int) $row['retry_attempts'], 'The initial attempt counts as attempt 1.');

        // B: the later retry inside the documented retention window — the
        // SAME request key recovers the SAME deterministic movement.
        $b = $this->spawnChild('retry-refund', [
            'refundRef'     => $refundRef,
            'gatewayStatus' => 'processed',
            'policy'        => 'paypal',
        ]);

        $outB = $this->awaitChild($b, 'M-R4 same-key retry B');

        $this->assertTrue($outB['ok'] === true, 'M-R4 retry B failed: ' . json_encode($outB));
        $this->assertSame('processed', (string) $outB['status']);
        $this->assertSame($initialKey, (string) $outB['providerRequestId'], 'The retry re-derived the EXACT same provider request id from the persisted refundRef.');

        $final = db()->table('refunds')
            ->select('status, provider_refund_id, retry_attempts, first_provider_request_at, retry_lease_token')
            ->where('payment_transaction_id', $txnId)
            ->get()
            ->getRowArray();

        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults(), 'One reservation through the lost response AND the recovery — never a new operation.');
        $this->assertSame('processed', (string) $final['status']);
        $this->assertSame('RFK-' . strtoupper(substr(sha1('refund-' . $refundRef), 0, 17)), (string) $final['provider_refund_id'], 'One provider movement identity — the key-derived deterministic movement.');
        $this->assertSame($frozenAnchor, (string) $final['first_provider_request_at'], 'The write-once first-request anchor never moved through the failed attempt and the recovery.');
        $this->assertSame(2, (int) $final['retry_attempts'], 'Exactly two attempts of ONE operation (initial + retry), one row.');
        $this->assertNull($final['retry_lease_token']);
        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'Exactly one committed refund event.');
    }

    // ----------------------------------------------------------------
    // Row staging (mirrors the RefundConcurrencyTest lane fixtures)
    // ----------------------------------------------------------------

    /** @return list{int, int, string, int, int} */
    private function stagePaidOrderWithVerifiedTransaction(string $orderNumber): array
    {
        $buyerId   = $this->insertUser();
        $orderId   = $this->insertPaidOrder($buyerId, $orderNumber);
        $attemptId = $this->insertAttempt($orderId, 'PAYID-RX');
        $txnId     = $this->insertVerifiedTransaction($attemptId, $orderId, 'ftxn-RX');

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
            'attempt_ref'        => 'PA-' . substr(bin2hex(random_bytes(16)), 0, 22),
            'order_id'           => $orderId,
            'provider'           => 'fake',
            'provider_reference' => $providerReference,
            'amount_minor'       => self::AMOUNT,
            'currency'           => 'USD',
            'status'             => 'succeeded',
            'redirect_url'       => '/webhooks/fake/pay-sandbox?ref=' . $providerReference,
            'return_url'         => '/account/orders',
            'cancel_url'         => null,
            'idempotency_key'    => 'conc-' . uniqid('', true),
            'created_at'         => date('Y-m-d H:i:s', time() - 7200),
            'updated_at'         => date('Y-m-d H:i:s', time() - 7200),
            'expires_at'         => date('Y-m-d H:i:s', time() + 3600),
        ]);

        return (int) db()->insertID();
    }

    private function insertVerifiedTransaction(int $attemptId, int $orderId, string $providerTxnId): int
    {
        db()->table('payment_transactions')->insert([
            'attempt_id'        => $attemptId,
            'provider'         => 'fake',
            'provider_txn_id'  => $providerTxnId,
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
