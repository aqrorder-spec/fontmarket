<?php

declare(strict_types=1);

namespace Tests\MysqlConcurrency;

use Tests\Support\Mysql\MysqlConcurrencyTestCase;

/**
 * MySQL 8.4 settlement concurrency evidence (session-19, F-10): the
 * repair pack's required race scenarios, executed against the REAL
 * migrated MySQL schema with INDEPENDENT child processes (one CI4 boot
 * + one MySQL connection each) driving the REAL application commands —
 * never mocks, never SQLite.
 *
 * Scenarios (deterministically coordinated through markers the child
 * workers touch while holding locks / stale reads):
 *
 *   S1  two reconciliation workers settle the same attempt
 *       simultaneously — one commits, the other resolves
 *       already-settled; exactly one verified transaction;
 *   S2  webhook + reconciliation settle the same attempt
 *       simultaneously — the webhook blocks on the attempt-row lock the
 *       settlement protocol holds, then resolves already-settled;
 *   S3  the same provider transaction id presented for two attempts —
 *       the schema UNIQUE provider_txn_id rejects the second settlement
 *       while the first is uncommitted/committed;
 *   S4  duplicate webhook delivery while the first delivery is
 *       in-flight — the UNIQUE provider_event_id intake race resolves
 *       through the duplicate-key re-read, never a raw DB error, never a
 *       double settlement;
 *   S5  worker interruption mid-settlement (kill while holding the
 *       lock) — MySQL rolls the open transaction back, zero partial
 *       state, the later retry of the SAME event settles cleanly.
 *
 * Every scenario asserts the acceptance invariants: one attempt → at
 * most one verified settlement; one provider transaction → at most one
 * attempt; one order → one paid transition (+ history row); one
 * settlement → one payment.succeeded outbox event; no terminal-state
 * regression.
 *
 * ENV-GATED: FONTMARKET_MYSQL_* (the dedicated CI step against the
 * mysql:8.4 service); without it the lane skips — SQLite runs are NOT
 * MySQL concurrency evidence.
 *
 * @covers PAY-003 PAY-004 PAY-006
 */
final class SettlementConcurrencyTest extends MysqlConcurrencyTestCase
{
    private const AMOUNT = 4500;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertDriverIsMysql();
    }

    // ----------------------------------------------------------------
    // S1 — two reconciliation workers, same attempt, simultaneous
    // ----------------------------------------------------------------

    public function testTwoReconciliationWorkersSettleTheSameAttemptOnce(): void
    {
        [$orderId, $orderNumber, $attemptId] = $this->stageOrderAndAttempt('FM-CONC-S1-000000000001', 'PAYID-S1');

        $args = $this->reconcileArgs('PAYID-S1', 'CAPTURE-S1');

        $a = $this->spawnChild('reconcile', $args);
        $b = $this->spawnChild('reconcile', $args);

        $outA = $this->awaitChild($a, 'worker A');
        $outB = $this->awaitChild($b, 'worker B');

        $this->assertTrue($outA['ok'] === true, 'S1 worker A failed: ' . json_encode($outA));
        $this->assertTrue($outB['ok'] === true, 'S1 worker B failed: ' . json_encode($outB));

        // Exactly one committed settlement across the two workers; the
        // loser resolves already-settled; NOBODY reports a failure.
        $this->assertSame(1, $outA['committed'] + $outB['committed'], 'Exactly one worker commits the settlement.');
        $this->assertSame(0, $outA['failed'] + $outB['failed'], 'Neither worker reports a failure.');
        $this->assertSame(
            1,
            $outA['alreadySettled'] + $outB['alreadySettled'],
            'The worker that lost the lock resolves already-settled (not re-settled, not failed).',
        );

        $this->assertSettlementInvariants($orderId, $attemptId, 'CAPTURE-S1', 'recon-PAYID-S1');
        $this->assertAttemptSucceeded($attemptId);
        $this->assertOrderPaidExactlyOnce($orderId, 'CAPTURE-S1');
    }

    // ----------------------------------------------------------------
    // S2 — webhook + reconciliation settle the same attempt
    // ----------------------------------------------------------------

    public function testWebhookBlocksOnTheLockAHeldReconciliationSettlementThenResolvesAlreadySettled(): void
    {
        [$orderId, $orderNumber, $attemptId] = $this->stageOrderAndAttempt('FM-CONC-S2-000000000001', 'PAYID-S2');

        // The settlement holder (the reconciliation settlement engine)
        // announces + holds the attempt-row lock mid-transaction.
        $holderMarker = $this->marker('s2-holder');
        $holder = $this->spawnChild('settle', [
            'attemptId'      => $attemptId,
            'providerTxnId'  => 'CAPTURE-S2',
            'providerEventId' => 'recon-PAYID-S2',
            'holdMarker'     => $holderMarker,
            'holdMs'         => 4000,
        ]);

        // The webhook for the same order/attempt enters WHILE the lock
        // is observably held: its settlement blocks on FOR UPDATE, the
        // holder commits, the webhook re-reads canonical state and
        // resolves already-settled — never a second settlement.
        $this->awaitMarker($holderMarker, 'settlement holder lock', $holder);

        $webhook = $this->spawnChild('webhook', $this->webhookArgs(
            'WH-S2-1',
            'CAPTURE-S2-WEBHOOK',
            $orderNumber,
        ));

        $outHolder  = $this->awaitChild($holder, 'settlement holder');
        $outWebhook = $this->awaitChild($webhook, 'webhook worker');

        $this->assertTrue($outHolder['ok'] === true, 'S2 settlement holder failed: ' . json_encode($outHolder));
        $this->assertSame('committed', $outHolder['status']);

        $this->assertTrue($outWebhook['ok'], 'The blocked webhook resolves — never a raw DB error.');
        $this->assertTrue($outWebhook['processed']);
        $this->assertSame(0, (int) $outWebhook['intakeDuplicateKeys']);

        $this->assertSame(1, $this->countRows('payment_transactions', ['attempt_id' => $attemptId]));
        $this->assertOrderPaidExactlyOnce($orderId, 'CAPTURE-S2');
        $this->assertOutboxEvents('payment.succeeded', 1, $orderId);
        $this->assertAttemptSucceeded($attemptId);
    }

    // ----------------------------------------------------------------
    // S3 — the same provider transaction id for two attempts
    // ----------------------------------------------------------------

    public function testOneProviderTransactionSettlesAtMostOneAttempt(): void
    {
        [$orderA, $orderNumberA, $attemptA] = $this->stageOrderAndAttempt('FM-CONC-S3-A00000000001', 'PAYID-S3A');
        [$orderB, $orderNumberB, $attemptB] = $this->stageOrderAndAttempt('FM-CONC-S3-B00000000001', 'PAYID-S3B');

        // Worker A holds its settlement mid-transaction with the
        // provider_txn_id entry (uncommitted) on the unique index.
        $holderMarker = $this->marker('s3-holder');
        $holder = $this->spawnChild('settle', [
            'attemptId'      => $attemptA,
            'providerTxnId'  => 'TXN-AMBIG',
            'providerEventId' => 'recon-PAYID-S3A',
            'holdMarker'     => $holderMarker,
            'holdMs'         => 4000,
        ]);
        $this->awaitMarker($holderMarker, 'S3 holder lock', $holder);

        // Worker B settles a DIFFERENT attempt with the SAME provider
        // transaction id: the schema UNIQUE (provider_txn_id) is the
        // guarantee — B's settlement fails (or pre-check-rejects), never
        // a second row.
        $workerB = $this->spawnChild('settle', [
            'attemptId'      => $attemptB,
            'providerTxnId'  => 'TXN-AMBIG',
            'providerEventId' => 'recon-PAYID-S3B',
        ]);

        $outHolder = $this->awaitChild($holder, 'S3 holder');
        $outB      = $this->awaitChild($workerB, 'S3 worker B');

        $this->assertTrue($outHolder['ok'] === true, 'S3 settlement holder failed: ' . json_encode($outHolder));
        $this->assertSame('committed', $outHolder['status']);

        $this->assertFalse($outB['ok'], 'The second attempt\'s settlement with the same provider transaction id does NOT succeed.');
        $this->assertNotSame('', (string) $outB['error'], 'The rejection carries the typed/DB failure surface.');

        // The invariant: exactly ONE row carries TXN-AMBIG, on attempt A.
        $this->assertSame(1, $this->countRows('payment_transactions', ['provider_txn_id' => 'TXN-AMBIG']));
        $this->assertSame(1, $this->countRows('payment_transactions', ['attempt_id' => $attemptA]));
        $this->assertSame(0, $this->countRows('payment_transactions', ['attempt_id' => $attemptB]));

        // No terminal regression: attempt A settled, attempt B untouched.
        $this->assertAttemptSucceeded($attemptA);
        $row = $this->fetchAttempt($attemptB);
        $this->assertSame('redirected', $row['status'], 'Attempt B stays unsettled (no partial state).');

        // Exactly the ONE order of the winner is paid.
        $this->assertSame(1, $this->countRows('orders', ['id' => $orderA, 'status' => 'paid']));
        $this->assertSame(1, $this->countRows('orders', ['id' => $orderB, 'status' => 'pending_payment']));
        $this->assertOutboxEvents('payment.succeeded', 1, $orderA);
        $this->assertOutboxEvents('payment.succeeded', 0, $orderB);
    }

    // ----------------------------------------------------------------
    // S4 — duplicate webhook delivery while the first is in-flight
    // ----------------------------------------------------------------

    public function testDuplicateWebhookDeliveryRacingTheIntakeResolvesThroughTheDuplicateKeyReRead(): void
    {
        [$orderId, $orderNumber, $attemptId] = $this->stageOrderAndAttempt('FM-CONC-S4-000000000001', 'PAYID-S4');

        // B first: its intake find returns the STALE null (nothing exists
        // yet), announces the marker, and holds — the duplicate-key
        // window is now open.
        $findMarker = $this->marker('s4-find');
        $b = $this->spawnChild('webhook', $this->webhookArgs('WH-S4-1', 'CAPTURE-S4', $orderNumber) + [
            'findHoldMarker' => $findMarker,
            'findHoldMs'    => 5000,
        ]);
        $this->awaitMarker($findMarker, 'intake race window', $b);

        // A delivers the SAME event while B's stale read is held: A's
        // intake row lands, A settles fully.
        $a = $this->spawnChild('webhook', $this->webhookArgs('WH-S4-1', 'CAPTURE-S4', $orderNumber));
        $outA = $this->awaitChild($a, 'first delivery');
        $this->assertTrue($outA['ok'] === true, 'S4 first delivery failed: ' . json_encode($outA));
        $this->assertTrue($outA['processed']);

        // B wakes, inserts, hits the UNIQUE provider_event_id duplicate
        // key — the re-read resolves the canonical row. Wave-3 PAY-006:
        // the canonical row is ALREADY DISPOSITIONED (delivery A settled
        // and stamped processed_at before B's re-read), so B closes as a
        // CLEAN DUPLICATE — the re-check fires BEFORE any dispatch:
        // exactly ONE webhook row, ONE settlement, ONE paid transition,
        // zero re-run effects.
        $outB = $this->awaitChild($b, 'duplicate delivery');

        $this->assertTrue($outB['ok'] === true, 'S4 duplicate delivery failed: ' . json_encode($outB));
        $this->assertSame(1, (int) $outB['intakeDuplicateKeys'], 'The duplicate insert provably hit the UNIQUE anchor.');
        $this->assertFalse($outB['processed'], 'The already-dispositioned row never re-runs the dispatch.');
        $this->assertTrue($outB['duplicate'], 'The racing re-delivery closes as a clean duplicate (PAY-006 wave 3).');

        $this->assertSame(1, $this->countRows('payment_webhook_events', ['provider_event_id' => 'WH-S4-1']));
        $this->assertSame(1, $this->countRows('payment_transactions', ['attempt_id' => $attemptId]));
        $this->assertOrderPaidExactlyOnce($orderId, 'CAPTURE-S4');
        $this->assertOutboxEvents('payment.succeeded', 1, $orderId);
        $this->assertAttemptSucceeded($attemptId);
    }

    // ----------------------------------------------------------------
    // S5 — worker interruption mid-settlement, retry settles cleanly
    // ----------------------------------------------------------------

    public function testInterruptionMidSettlementRollsBackAndTheRetryResumesTheUndispositionedEvent(): void
    {
        [$orderId, $orderNumber, $attemptId] = $this->stageOrderAndAttempt('FM-CONC-S5-000000000001', 'PAYID-S5');

        // A is killed WHILE holding the settlement transaction (the
        // markProcessed hold runs inside it): MySQL rolls the open
        // transaction back on connection death.
        $killMarker = $this->marker('s5-kill');
        $a = $this->spawnChild('webhook', $this->webhookArgs('WH-S5-1', 'CAPTURE-S5', $orderNumber) + [
            'markHoldMarker' => $killMarker,
            'markHoldMs'     => 8000,
        ]);
        $this->awaitMarker($killMarker, 'interruption point', $a);
        $this->killChild($a, 'interrupted worker');

        // Zero partial state: the intake row exists (autocommitted) but
        // is UNDISPOSITIONED; nothing settled, nothing paid.
        $this->assertSame(1, $this->countRows('payment_webhook_events', ['provider_event_id' => 'WH-S5-1']));
        $this->assertSame(1, $this->countRows('payment_webhook_events', ['provider_event_id' => 'WH-S5-1', 'processed_at' => null]));
        $this->assertSame(0, $this->countRows('payment_transactions', ['attempt_id' => $attemptId]));
        $this->assertSame(1, $this->countRows('orders', ['id' => $orderId, 'status' => 'pending_payment']));
        $this->assertOutboxEvents('payment.succeeded', 0, $orderId);

        // The retry (the provider redelivers / the scheduler reruns):
        // the undispositioned row is resumed and settles cleanly.
        $retry = $this->spawnChild('webhook', $this->webhookArgs('WH-S5-1', 'CAPTURE-S5', $orderNumber));
        $out   = $this->awaitChild($retry, 'retry delivery');

        $this->assertTrue($out['ok'] === true, 'S5 retry delivery failed: ' . json_encode($out));
        $this->assertTrue($out['processed']);
        $this->assertSame(0, (int) $out['intakeDuplicateKeys']);

        $this->assertSame(1, $this->countRows('payment_webhook_events', ['provider_event_id' => 'WH-S5-1']));
        $this->assertSame(0, $this->countRows('payment_webhook_events', ['provider_event_id' => 'WH-S5-1', 'processed_at' => null]));
        $this->assertOrderPaidExactlyOnce($orderId, 'CAPTURE-S5');
        $this->assertAttemptSucceeded($attemptId);
    }

    // =================================================================
    // Staging + assertion helpers (MySQL lane)
    // =================================================================

    /**
     * @return array{0: int, 1: string, 2: int} orderId, orderNumber, attemptId
     */
    private function stageOrderAndAttempt(string $orderNumber, string $providerReference): array
    {
        $buyerId = $this->insertUser();
        $orderId = $this->insertOrder($buyerId, $orderNumber);

        $attemptId = $this->insertAttempt($orderId, $providerReference);

        return [$orderId, $orderNumber, $attemptId];
    }

    private function insertUser(): int
    {
        // The production users schema (Shield) carries NO email column
        // (emails live in auth_identities; users.email exists only on the
        // SQLite test lane's staging shim) — insert the minimal real row.
        db()->table('users')->insert([
            'username' => 'conc-' . substr(uniqid('', true), 0, 25),
        ]);

        return (int) db()->insertID();
    }

    private function insertOrder(int $buyerId, string $orderNumber): int
    {
        db()->table('orders')->insert([
            'order_number'   => $orderNumber,
            'buyer_id'       => $buyerId,
            'status'         => 'pending_payment',
            'currency'       => 'USD',
            'subtotal_minor' => self::AMOUNT,
            'total_minor'    => self::AMOUNT,
            'idempotency_key' => 'conc-' . uniqid('', true),
            'created_at'     => date('Y-m-d H:i:s'),
            'updated_at'     => date('Y-m-d H:i:s'),
        ]);

        return (int) db()->insertID();
    }

    private function insertAttempt(int $orderId, string $providerReference): int
    {
        db()->table('payment_attempts')->insert([
            // 'PA-' + 22 base62 chars (the entity's REFERENCE_PATTERN —
            // uniqid() contains a DOT and is NOT base62; the child's
            // PaymentAttempt::fromRow hydration enforces the shape).
            'attempt_ref'       => 'PA-' . substr(bin2hex(random_bytes(16)), 0, 22),
            'order_id'         => $orderId,
            'provider'         => 'fake',
            'amount_minor'     => self::AMOUNT,
            'currency'         => 'USD',
            'status'           => 'redirected',
            'redirect_url'     => '/webhooks/fake/pay-sandbox?ref=' . $providerReference,
            'return_url'       => '/account/orders',
            'idempotency_key'  => 'conc-' . uniqid('', true),
            'provider_reference' => $providerReference,
            'created_at'       => gmdate('Y-m-d H:i:s', time() - 7200), // older than the reconcile window
            'updated_at'       => gmdate('Y-m-d H:i:s', time() - 7200),
            'expires_at'       => gmdate('Y-m-d H:i:s', time() + 86400),
        ]);

        return (int) db()->insertID();
    }

    /** @return array<string, mixed> */
    private function reconcileArgs(string $reference, string $providerTxnId): array
    {
        return [
            'reference'    => $reference,
            'providerTxnId' => $providerTxnId,
            'amountMinor'  => self::AMOUNT,
            'currency'    => 'USD',
        ];
    }

    /** @return array<string, mixed> */
    private function webhookArgs(string $providerEventId, string $providerTxnId, string $orderNumber): array
    {
        return [
            'providerEventId' => $providerEventId,
            'providerTxnId'   => $providerTxnId,
            'eventKind'       => 'payment_succeeded',
            'orderReference' => $orderNumber,
            'amountMinor'     => self::AMOUNT,
            'currency'        => 'USD',
        ];
    }

    /**
     * The invariant block: exactly one verified transaction for the
     * attempt (with the expected provider identity), exactly one
     * payment.succeeded outbox event, exactly one paid transition with
     * its history row.
     */
    private function assertSettlementInvariants(int $orderId, int $attemptId, string $providerTxnId, string $providerEventId): void
    {
        $this->assertSame(1, $this->countRows('payment_transactions', ['attempt_id' => $attemptId]));
        $this->assertSame(1, $this->countRows('payment_transactions', ['attempt_id' => $attemptId, 'status' => 'verified', 'provider_txn_id' => $providerTxnId]));
        $this->assertSame(1, $this->countRows('payment_transactions', ['provider_txn_id' => $providerTxnId]));
        $this->assertSame(1, $this->countRows('payment_transactions', ['provider_event_id' => $providerEventId]));

        $this->assertOutboxEvents('payment.succeeded', 1, $orderId);
        $this->assertOrderPaidExactlyOnce($orderId, $providerTxnId);
    }

    private function assertAttemptSucceeded(int $attemptId): void
    {
        $row = $this->fetchAttempt($attemptId);
        $this->assertSame('succeeded', $row['status'], 'No terminal regression on the attempt.');
    }

    private function assertOrderPaidExactlyOnce(int $orderId, string $providerTxnId): void
    {
        $this->assertSame(1, $this->countRows('orders', ['id' => $orderId, 'status' => 'paid']));

        $history = db()->table('order_status_histories')
            ->where('order_id', $orderId)
            ->where('to_status', 'paid')
            ->countAllResults();
        $this->assertSame(1, $history, 'Exactly one paid transition in the order history.');
    }

    private function assertOutboxEvents(string $eventName, int $expected, int $orderId): void
    {
        $count = db()->table('outbox_events')
            ->where('event_name', $eventName)
            ->where('aggregate_id', (string) $orderId)
            ->countAllResults();
        $this->assertSame($expected, $count, sprintf('%d %s event(s) expected for order %d.', $expected, $eventName, $orderId));
    }

    /** @return array<string, mixed> */
    private function fetchAttempt(int $attemptId): array
    {
        $row = db()->table('payment_attempts')->where('id', $attemptId)->limit(1)->get()->getRowArray();

        $this->assertNotNull($row, 'The attempt row must exist.');

        return $row;
    }
}
