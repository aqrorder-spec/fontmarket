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
 *   R5   P1-RF-02 follow-up — two workers RETRY the same reservation:
 *       the lease admits exactly one outbound owner; the second worker
 *       answers typed already-in-progress with ZERO provider I/O; one
 *       row, one movement, one committed refund event.
 *
 *   R6   P1-RF-02 follow-up — the provider succeeded but the response
 *       was LOST: the retry within the retention window replays the
 *       SAME idempotency key and receives the SAME deterministic
 *       movement; one local reservation, one provider movement, one
 *       outbox event.
 *
 *   R7   P1-RF-02 follow-up — the webhook vs RETRY race: the webhook
 *       confirms the movement while the retry's provider call is in
 *       flight; both converge onto the SAME reservation — exactly one
 *       processed transition, one order mutation, one outbox event.
 *
 *   R8   P1-RF-02 follow-up — retention EXPIRED with an unknown
 *       movement: no mutating provider POST occurs; one durable
 *       manual-reconciliation case + audit; the reservation still
 *       consumes the F-04 cap.
 *
 *   R9   P1-RF-02 follow-up — KNOWN movement recovery: two workers may
 *       reconcile the same known id; GET-only operations converge with
 *       ONE finalization (the second worker answers the committed view).
 *
 *   R10  P1-RF-02 follow-up — the unmatched no-anchor DUPLICATE
 *       delivery: two workers process the same provider event; the
 *       webhook row is disposed exactly once and ONE unmatched audit
 *       row is committed.
 *
 *   R11  P1-FIN-RR-01 — a stale worker (expired lease, reclaimed by a
 *       newer token) can never release, anchor, or finalize the newer
 *       worker's state; the honest stale answer is typed
 *       already-in-progress while the newer lease is live.
 *
 *   R12  P1-FIN-RR-03/RR-06 — two operators with conflicting decisions
 *       commit exactly ONE consistent verdict (refund and case agree);
 *       a late same-decision replay duplicates nothing; a resolved case
 *       whose verdict contradicts the terminal refund is never
 *       misreported as a successful replay (typed conflict).
 *
 *   R13  P1-FIN-RR-05 — the stored lease token is NULL (a later worker
 *       claimed and legitimately released its own ambiguous attempt):
 *       the stale worker's old token is refused (NULL is not
 *       ownership), the row mutates nothing, and the canonical
 *       fresh-claim path still converges the SAME operation.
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
    // R5 (P1-RF-02 follow-up) — concurrent retry of the same reservation
    // ----------------------------------------------------------------

    public function testTwoConcurrentRetriesOfOneReservationAdmitOneOutboundOwner(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R5-000000000001');

        $refundRef = 'RF-' . $this->opaque22('r5');
        $refundId  = $this->insertOpenReservation($txnId, $orderId, $buyerId, $refundRef, 2500, [
            'first_provider_request_at' => date('Y-m-d H:i:s', time() - 3600),
            'retry_attempts'            => 1,
            'last_attempt_at'           => date('Y-m-d H:i:s', time() - 3600),
        ]);

        // Worker A claims the lease and HOLDS mid-provider-call.
        $hold = $this->marker('r5-provider-hold');

        $a = $this->spawnChild('retry-refund', [
            'refundRef'          => $refundRef,
            'providerHoldMarker' => $hold,
            'providerHoldMs'     => 1500,
            'amountMinor'       => 2500,
        ]);

        $this->awaitMarker($hold, 'retry worker A holding mid-provider-call');

        // Worker B meets the LIVE lease: typed already-in-progress,
        // ZERO provider I/O.
        $b = $this->spawnChild('retry-refund', ['refundRef' => $refundRef]);

        $outB = $this->awaitChild($b, 'R5 retry worker B');

        $this->assertTrue($outB['ok'] === true, 'R5 worker B failed: ' . json_encode($outB));
        $this->assertSame('already-in-progress', $outB['outcome'], 'The live lease admits exactly one outbound owner.');
        $this->assertNull($outB['providerRequestId'], 'Worker B NEVER reached the provider.');

        $outA = $this->awaitChild($a, 'R5 retry worker A');

        $this->assertTrue($outA['ok'] === true, 'R5 worker A failed: ' . json_encode($outA));
        $this->assertSame('retried', $outA['outcome']);
        $this->assertSame('processed', $outA['status']);
        $this->assertSame('refund-' . $refundRef, $outA['providerRequestId'], 'The retry carried the SAME derived operation key.');

        // ONE reservation row, ONE movement, ONE committed event.
        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults());

        $refund = db()->table('refunds')->select('status, provider_refund_id, retry_lease_token')->where('id', $refundId)->get()->getRowArray();
        $this->assertSame('processed', $refund['status']);
        $this->assertNotNull($refund['provider_refund_id']);
        $this->assertNull($refund['retry_lease_token'], 'The finalizer cleared the lease with the committed outcome.');

        $events = (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults();
        $this->assertSame(1, $events, 'Exactly one refund event through the whole race.');
    }

    // ----------------------------------------------------------------
    // R6 (P1-RF-02 follow-up) — provider succeeded, response lost
    // ----------------------------------------------------------------

    public function testALostResponseThenRetryReplaysTheSameKeyAndMovement(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R6-000000000001');

        $refundRef = 'RF-' . $this->opaque22('r6');
        $refundId  = $this->insertOpenReservation($txnId, $orderId, $buyerId, $refundRef, 2500, [
            'first_provider_request_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);

        // Worker A: the provider's movement is (unknowably) committed but
        // the response is LOST — the ambiguous posture.
        $a = $this->spawnChild('retry-refund', ['refundRef' => $refundRef, 'failRefund' => true]);

        $outA = $this->awaitChild($a, 'R6 lost-response worker');

        $this->assertSame('unavailable', $outA['outcome'], 'The lost response surfaces as the ambiguous posture: ' . json_encode($outA));

        $row = db()->table('refunds')->select('status, provider_refund_id, retry_lease_token')->where('id', $refundId)->get()->getRowArray();
        $this->assertSame('requested', $row['status'], 'A timeout never releases the reservation.');
        $this->assertNull($row['retry_lease_token'], 'The failed attempt released its lease.');

        // Worker B: the retry within the retention window — the SAME
        // derived key answers the SAME deterministic movement.
        $b = $this->spawnChild('retry-refund', ['refundRef' => $refundRef]);

        $outB = $this->awaitChild($b, 'R6 retry worker');

        $this->assertSame('retried', $outB['outcome'], 'R6 retry: ' . json_encode($outB));
        $this->assertSame('refund-' . $refundRef, $outB['providerRequestId']);
        $this->assertSame('refund-' . $refundRef, $outA['providerRequestId'], 'Both attempts of one operation carry the SAME key (A journaled its request before the transport failure).');

        // The deterministic movement id (derived from the operation key):
        // ONE provider movement identity recorded locally.
        $expectedMovement = 'RFK-' . strtoupper(substr(sha1('refund-' . $refundRef), 0, 17));

        $refund = db()->table('refunds')->select('status, provider_refund_id')->where('id', $refundId)->get()->getRowArray();
        $this->assertSame('processed', $refund['status']);
        $this->assertSame($expectedMovement, $refund['provider_refund_id'], 'The movement is the deterministic identity of the operation key — one movement through the ambiguity.');

        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults());
        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'ONE finance event per operation — never two through the ambiguity.');
    }

    // ----------------------------------------------------------------
    // R7 (P1-RF-02 follow-up) — webhook vs retry race
    // ----------------------------------------------------------------

    public function testAWebhookConvergingWhileTheRetryIsInFlightProducesOneFinalization(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R7-000000000001');

        $refundRef = 'RF-' . $this->opaque22('r7');
        $refundId  = $this->insertOpenReservation($txnId, $orderId, $buyerId, $refundRef, 2500, [
            'first_provider_request_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);

        $movement = 'RFK-' . strtoupper(substr(sha1('refund-' . $refundRef), 0, 17));

        $hold = $this->marker('r7-provider-hold');

        // The retry worker holds mid-provider-call (reservation open).
        $retry = $this->spawnChild('retry-refund', [
            'refundRef'          => $refundRef,
            'providerRefundId'   => $movement,
            'providerHoldMarker' => $hold,
            'providerHoldMs'     => 1500,
        ]);

        $this->awaitMarker($hold, 'the retry worker holding mid-provider-call');

        // The webhook confirms the SAME movement while the retry is in
        // flight (exact identity: the operation's own refundRef + the
        // original capture + the deterministic movement id).
        $webhook = $this->spawnChild('webhook', [
            'providerEventId'   => 'evt-R7-1',
            'providerRefundId'  => $movement,
            'refundRef'         => $refundRef,
            'providerCaptureId' => 'ftxn-RX',
            'eventKind'         => 'refund_processed',
            'orderReference'    => $orderNumber,
            'amountMinor'       => 2500,
            'currency'          => 'USD',
        ]);

        $outWebhook = $this->awaitChild($webhook, 'R7 refund webhook');
        $outRetry   = $this->awaitChild($retry, 'R7 retry worker');

        $this->assertTrue($outWebhook['processed'] === true, 'The webhook converged: ' . json_encode($outWebhook));
        $this->assertTrue($outRetry['ok'] === true, 'The retry stayed healthy through the race: ' . json_encode($outRetry));
        $this->assertSame('processed', $outRetry['status'], 'The racing retry answers the committed view.');

        // ONE row, ONE processed transition, ONE order mutation, ONE event.
        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults());

        $refund = db()->table('refunds')->select('refund_ref, status, provider_refund_id, processed_at')->where('id', $refundId)->get()->getRowArray();
        $this->assertSame($refundRef, $refund['refund_ref']);
        $this->assertSame('processed', $refund['status']);
        $this->assertSame($movement, $refund['provider_refund_id']);
        $this->assertNotNull($refund['processed_at'], 'Exactly ONE processed transition — the webhook closed it; the retry no-oped.');

        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'ONE finance event through the whole race.');

        $order = db()->table('orders')->select('status')->where('id', $orderId)->get()->getRowArray();
        $this->assertSame('partially_refunded', $order['status'], 'ONE order mutation.');
    }

    // ----------------------------------------------------------------
    // R8 (P1-RF-02 follow-up) — expired retention + unknown movement
    // ----------------------------------------------------------------

    public function testAnExpiredRetentionWindowWithAnUnknownMovementBecomesAManualCase(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R8-000000000001');

        $refundRef = 'RF-' . $this->opaque22('r8');
        $refundId  = $this->insertOpenReservation($txnId, $orderId, $buyerId, $refundRef, 2500, [
            // first request 50 days ago: OUTSIDE the 40-day safe replay window.
            'first_provider_request_at' => date('Y-m-d H:i:s', time() - 50 * 86400),
        ]);

        $worker = $this->spawnChild('retry-refund', ['refundRef' => $refundRef, 'policy' => 'paypal']);

        $out = $this->awaitChild($worker, 'R8 expired-window worker');

        $this->assertTrue($out['ok'] === true, 'R8 failed: ' . json_encode($out));
        $this->assertSame('manual-review', $out['outcome'], 'The expired window routes to the durable manual case.');
        $this->assertNull($out['providerRequestId'], 'NO mutating provider POST occurs after the window expires.');

        // The visible manual-reconciliation case.
        $case = db()->table('refund_recovery_cases')->where('refund_id', $refundId)->limit(1)->get()->getRowArray();
        $this->assertNotNull($case, 'The durable manual case exists.');
        $this->assertSame('open', $case['status']);
        $this->assertSame('retention_expired_unknown_movement', $case['reason_code']);
        $this->assertSame($refundRef, $case['refund_ref']);

        // The reservation still consumes the F-04 cap; nothing settled.
        $refund = db()->table('refunds')->select('status, provider_refund_id')->where('id', $refundId)->get()->getRowArray();
        $this->assertSame('requested', $refund['status']);
        $this->assertNull($refund['provider_refund_id']);

        $reserved = (int) db()->table('refunds')
            ->select('COALESCE(SUM(amount_minor), 0) AS total')
            ->where('payment_transaction_id', $txnId)
            ->where('status !=', 'rejected')
            ->get()
            ->getRowArray()['total'];
        $this->assertSame(2500, $reserved, 'The ambiguous operation still consumes the F-04 cap.');

        $this->assertSame(0, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults());
    }

    // ----------------------------------------------------------------
    // R9 (P1-RF-02 follow-up) — known movement recovery (GET only)
    // ----------------------------------------------------------------

    public function testTwoWorkersReconcilingTheSameKnownMovementConvergeWithOneFinalization(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R9-000000000001');

        $refundRef = 'RF-' . $this->opaque22('r9');
        $movement  = 'RFK-R9-KNOWN';
        $refundId  = $this->insertOpenReservation($txnId, $orderId, $buyerId, $refundRef, 2500, [
            'provider_refund_id' => $movement,
            'status'             => 'approved',
            'first_provider_request_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);

        $resource = [
            'resourceProviderRefundId' => $movement,
            'resourceCustomId'        => $refundRef,
            'resourceCaptureId'       => 'ftxn-RX',
            'resourceAmount'          => 2500,
            'resourceCurrency'       => 'USD',
            'resourceStatus'          => 'processed',
        ];

        $a = $this->spawnChild('retry-refund', ['refundRef' => $refundRef] + $resource);
        $outA = $this->awaitChild($a, 'R9 recovery worker A');

        $this->assertSame('recovered', $outA['outcome'], 'Worker A recovered by the resource lookup: ' . json_encode($outA));
        $this->assertNull($outA['providerRequestId'], 'Known movement recovery is GET-only — a POST is NEVER sent.');

        // Worker B reconciles the SAME known movement after A: the
        // committed view, no second finalization.
        $b = $this->spawnChild('retry-refund', ['refundRef' => $refundRef] + $resource);
        $outB = $this->awaitChild($b, 'R9 recovery worker B');

        $this->assertTrue($outB['ok'] === true, 'R9 worker B failed: ' . json_encode($outB));
        $this->assertSame('already-closed', $outB['outcome'], 'The second worker answers the committed view.');
        $this->assertSame('processed', $outB['status']);
        $this->assertNull($outB['providerRequestId'], 'Worker B never reached the provider either.');

        // ONE row, ONE processed state, ONE finance event.
        $refund = db()->table('refunds')->select('status, provider_refund_id')->where('id', $refundId)->get()->getRowArray();
        $this->assertSame('processed', $refund['status']);
        $this->assertSame($movement, $refund['provider_refund_id']);

        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'ONE finalization through both workers.');
    }

    // ----------------------------------------------------------------
    // R10 (P1-RF-02 follow-up) — unmatched no-anchor duplicate delivery
    // ----------------------------------------------------------------

    public function testAnUnmatchedNoAnchorWebhookIsDisposedOnceUnderDuplicateDelivery(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R10-0000000001');

        // A FOREIGN refund movement with NO local anchor: custom id and
        // capture resolve nothing.
        $event = [
            'providerEventId'   => 'evt-R10-FOREIGN',
            'providerRefundId' => 'M-R10-FOREIGN',
            'refundRef'        => 'RF-FOREIGN-R10-OPERATION',
            'providerCaptureId' => 'ftxn-R10-FOREIGN',
            'eventKind'        => 'refund_processed',
            'orderReference'   => $orderNumber,
            'amountMinor'      => 1000,
            'currency'         => 'USD',
        ];

        // TWO workers deliver the SAME provider event concurrently.
        $a = $this->spawnChild('webhook', $event + ['findHoldMarker' => $this->marker('r10-find-a'), 'findHoldMs' => 800]);
        $b = $this->spawnChild('webhook', $event);

        $outA = $this->awaitChild($a, 'R10 delivery A');
        $outB = $this->awaitChild($b, 'R10 delivery B');

        $this->assertTrue($outA['ok'] === true && $outB['ok'] === true, 'Both deliveries stayed healthy: ' . json_encode([$outA, $outB]));

        // The webhook row is disposed EXACTLY once...
        $row = db()->table('payment_webhook_events')->where('provider_event_id', 'evt-R10-FOREIGN')->limit(1)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertNotNull($row['processed_at'], 'The event is dispositioned.');
        $this->assertSame(1, (int) db()->table('payment_webhook_events')->where('provider_event_id', 'evt-R10-FOREIGN')->countAllResults(), 'ONE intake row for the duplicate delivery.');

        // ...and exactly ONE unmatched audit row is committed (the atomic
        // no-anchor disposition is duplicate-safe).
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'payment.refund_unmatched')->countAllResults(), 'The unmatched disposition + its audit committed exactly once.');

        // No refund row was EVER created by a webhook.
        $this->assertSame(0, (int) db()->table('refunds')->where('payment_transaction_id', $txnId)->countAllResults());
    }

    // ----------------------------------------------------------------
    // R11 (P1-FIN-RR-01) — stale worker fencing: A's expired lease,
    // reclaimed by B, can never mutate B's state
    // ----------------------------------------------------------------

    public function testAStaleWorkerCannotReleaseAnchorOrFinalizeTheNewerWorkersState(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R11-0000000001');

        $refundRef = 'RF-' . $this->opaque22('r11');
        $refundId  = $this->insertOpenReservation($txnId, $orderId, $buyerId, $refundRef, 2500, [
            'first_provider_request_at' => date('Y-m-d H:i:s', time() - 3600),
            'retry_attempts'            => 1,
            'last_attempt_at'           => date('Y-m-d H:i:s', time() - 3600),
        ]);

        // (1) Worker A claims the lease and HOLDS mid-provider-call.
        $holdA = $this->marker('r11-a-hold');

        $a = $this->spawnChild('retry-refund', [
            'refundRef'          => $refundRef,
            'providerHoldMarker' => $holdA,
            'providerHoldMs'     => 6000,
        ]);

        $this->awaitMarker($holdA, 'R11 worker A holding mid-provider-call');

        // A's claim is the live lease: capture token A + its metadata.
        $claimA = db()->table('refunds')
            ->select('retry_lease_token, retry_lease_expires_at, retry_attempts, last_attempt_at')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($claimA['retry_lease_token'], 'Worker A holds the live claim.');
        $tokenA = (string) $claimA['retry_lease_token'];
        $attemptsAfterA = (int) $claimA['retry_attempts'];

        // (2) Simulate lease A's TTL expiry (the race's premise).
        db()->table('refunds')
            ->where('id', $refundId)
            ->update(['retry_lease_expires_at' => date('Y-m-d H:i:s', time() - 60)]);

        // (3) Worker B reclaims with a FRESH token and HOLDS mid-call.
        $holdB = $this->marker('r11-b-hold');

        $b = $this->spawnChild('retry-refund', [
            'refundRef'          => $refundRef,
            'providerHoldMarker' => $holdB,
            'providerHoldMs'     => 6000,
        ]);

        $this->awaitMarker($holdB, 'R11 worker B reclaimed and holding mid-provider-call');

        $claimB = db()->table('refunds')
            ->select('retry_lease_token, retry_lease_expires_at, retry_attempts, last_attempt_at, provider_refund_id')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        $tokenB = (string) $claimB['retry_lease_token'];
        $this->assertNotSame($tokenA, $tokenB, 'Worker B owns a FRESH token.');
        $this->assertNotNull($claimB['retry_lease_expires_at'], 'Token B carries a live expiry.');
        $this->assertSame($attemptsAfterA + 1, (int) $claimB['retry_attempts'], 'B bumped its own attempt counter.');

        // (4) STALE operations from Worker A — the old token must mutate
        // NOTHING: neither the lease, the movement, the attempt metadata,
        // nor any audit/finalization row.
        $staleRelease = $this->spawnChild('stale-lease-op', [
            'refundRef' => $refundRef,
            'refundId'  => $refundId,
            'token'     => $tokenA,
            'op'        => 'release',
        ]);

        $staleAnchor = $this->spawnChild('stale-lease-op', [
            'refundRef' => $refundRef,
            'refundId'  => $refundId,
            'token'     => $tokenA,
            'op'        => 'anchor',
            'movement'  => 'RFK-STALE-A-ANCHOR',
        ]);

        $outRelease = $this->awaitChild($staleRelease, 'R11 stale release');
        $outAnchor  = $this->awaitChild($staleAnchor, 'R11 stale anchor');

        $this->assertTrue($outRelease['ok'] === true, 'R11 stale release child: ' . json_encode($outRelease));
        $this->assertFalse((bool) $outRelease['released'], 'The compare-and-set release REFUSED the stale token — zero rows changed.');
        $this->assertTrue($outAnchor['ok'] === true, 'R11 stale anchor child: ' . json_encode($outAnchor));
        $this->assertTrue((bool) $outAnchor['refused'], 'The stale anchor was fenced with the typed RetryClaimStale.');

        // (5) Worker B's state survives the stale operations untouched.
        $afterStale = db()->table('refunds')
            ->select('retry_lease_token, retry_lease_expires_at, retry_attempts, last_attempt_at, provider_refund_id, status')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        $this->assertSame($tokenB, $afterStale['retry_lease_token'], 'Token B still owns the lease after the stale ops.');
        $this->assertSame($claimB['retry_lease_expires_at'], $afterStale['retry_lease_expires_at'], 'Token B expiry unchanged.');
        $this->assertSame($claimB['retry_attempts'], $afterStale['retry_attempts'], 'B attempt counter not stomped.');
        $this->assertSame($claimB['last_attempt_at'], $afterStale['last_attempt_at'], 'B last-attempt not stomped.');
        $this->assertNull($afterStale['provider_refund_id'], 'No movement anchored by the stale worker.');
        $this->assertSame('requested', $afterStale['status'], 'The reservation stays open — the stale worker never finalized.');

        // (6) No audit row for the stale worker's anchor attempt, and no
        // finalization audit/event exists yet for this refund.
        $this->assertSame(0, (int) db()->table('audit_logs')
            ->where('action', 'payment.refund_unresolved')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'The stale anchor wrote no audit.');
        $this->assertSame(0, (int) db()->table('audit_logs')
            ->where('action', 'finance.refund_processed')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'No finalization audit from the stale worker.');

        // (7) Worker A's own concluding attempt (its provider call now
        // resolves): the fencing refusal answers honestly, mutates
        // nothing, and B still owns the row.
        $outA = $this->awaitChild($a, 'R11 stale worker A conclusion');

        $this->assertTrue($outA['ok'] === true, 'R11 worker A failed: ' . json_encode($outA));
        $this->assertNotSame('retried', $outA['outcome'], 'A stale worker NEVER converges the row.');
        $this->assertSame('already-in-progress', $outA['outcome'], 'The honest stale answer: the newer claim owns the operation.');

        // (8) Worker B's valid operation completes and the reservation
        // settles exactly once.
        $outB = $this->awaitChild($b, 'R11 worker B conclusion');

        $this->assertTrue($outB['ok'] === true, 'R11 worker B failed: ' . json_encode($outB));
        $this->assertSame('retried', $outB['outcome']);
        $this->assertSame('processed', $outB['status']);

        $final = db()->table('refunds')
            ->select('status, provider_refund_id, retry_lease_token')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        $this->assertSame('processed', $final['status']);
        $this->assertSame('RFK-' . strtoupper(substr(sha1('refund-' . $refundRef), 0, 17)), $final['provider_refund_id'], 'The ONE movement is the deterministic operation identity.');
        $this->assertNull($final['retry_lease_token'], 'The committed outcome cleared the lease exactly once.');
        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'ONE finance event through the whole stale-worker race.');
        $this->assertSame(1, (int) db()->table('audit_logs')
            ->where('action', 'finance.refund_processed')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'ONE finalization audit (B\'s) — the stale attempt wrote none.');
    }

    // ----------------------------------------------------------------
    // R12 (P1-FIN-RR-03) — two operators, conflicting decisions: the
    // FIRST committed decision wins; the late caller is refused
    // ----------------------------------------------------------------

    public function testTwoOperatorsWithConflictingDecisionsCommitExactlyOne(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R12-0000000001');

        // F-06 lesson (run 51428563098): resolved_by is FK-bound to
        // users.id — the acting operators must be REAL users rows or
        // InnoDB rejects the resolution UPDATE inside the boundary.
        $operatorA = $this->insertAuthorizedOperator();
        $operatorB = $this->insertAuthorizedOperator();
        $operatorLate = $this->insertAuthorizedOperator();

        $refundRef = 'RF-' . $this->opaque22('r12');
        $refundId  = $this->insertOpenReservation($txnId, $orderId, $buyerId, $refundRef, 2500, [
            'first_provider_request_at' => date('Y-m-d H:i:s', time() - 86400 * 60),
        ]);

        // The OPEN recovery case the two operators race to resolve.
        db()->table('refund_recovery_cases')->insert([
            'refund_id'               => $refundId,
            'refund_ref'              => $refundRef,
            'payment_transaction_id'  => $txnId,
            'order_id'               => $orderId,
            'provider'               => 'fake',
            'provider_capture_id'    => 'ftxn-RX',
            'amount_minor'           => 2500,
            'currency'               => 'USD',
            'reason_code'            => 'retention_expired_unknown_movement',
            'status'                 => 'open',
            'created_at'             => date('Y-m-d H:i:s'),
            'updated_at'             => date('Y-m-d H:i:s'),
        ]);

        // Operator A decides processed; operator B decides rejected —
        // CONCURRENTLY, against the SAME case.
        $a = $this->spawnChild('resolve-manual', [
            'refundRef' => $refundRef,
            'actorId'   => $operatorA,
            'decision'  => 'processed',
            'evidence'  => 'evidence://operator-a',
        ]);

        $b = $this->spawnChild('resolve-manual', [
            'refundRef' => $refundRef,
            'actorId'   => $operatorB,
            'decision'  => 'rejected',
            'evidence'  => 'evidence://operator-b',
        ]);

        $outA = $this->awaitChild($a, 'R12 operator A (processed)');
        $outB = $this->awaitChild($b, 'R12 operator B (rejected)');

        $this->assertTrue($outA['ok'] === true && $outB['ok'] === true, 'Both operators stayed healthy: ' . json_encode([$outA, $outB]));

        // Exactly ONE decision committed; the loser received the typed
        // conflict (never an overwrite, never an error). The winner is
        // whichever operator serialized FIRST — the assertions stay
        // winner-agnostic.
        $statuses = [$outA['status'], $outB['status']];
        $this->assertContains('conflict', $statuses, 'The late contradicting decision is refused with the typed conflict: ' . json_encode([$outA, $outB]));

        $winner = $outA['status'] === 'conflict' ? $outB['status'] : $outA['status'];
        $this->assertContains($winner, ['processed', 'rejected'], 'Exactly ONE decision committed (the other was refused): ' . json_encode([$outA, $outB]));

        $winnerActor    = $winner === 'processed' ? $operatorA : $operatorB;
        $winnerEvidence = $winner === 'processed' ? 'evidence://operator-a' : 'evidence://operator-b';

        // The refund and the case CARRY THE SAME verdict, committed by ONE
        // operator whose stamps stand.
        $refund = db()->table('refunds')->select('status')->where('id', $refundId)->get()->getRowArray();
        $this->assertSame($winner, $refund['status'], 'The winner converged the refund.');

        $case = db()->table('refund_recovery_cases')->select('status, resolution, resolved_by, evidence_ref')->where('refund_id', $refundId)->get()->getRowArray();
        $this->assertSame('resolved', $case['status']);
        $this->assertSame($winner, $case['resolution'], 'The case verdict mirrors the refund verdict.');
        $this->assertSame($winnerActor, (int) $case['resolved_by'], 'The WINNER operator stands.');
        $this->assertSame($winnerEvidence, $case['evidence_ref'], 'The WINNER evidence stands.');

        // ONE resolution audit for the refund + case; the losing decision
        // wrote no resolution of its own. The finance event exists only for
        // the processed verdict (rejection settles no money movement).
        $this->assertSame(1, (int) db()->table('audit_logs')
            ->where('action', 'payment.refund_recovery_resolved')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'ONE resolution audit — the committed decision only.');
        $this->assertSame($winner === 'processed' ? 1 : 0, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'ONE finance event only for a processed verdict.');

        // A late replay of the SAME decision is the idempotent no-op — the
        // committed stamps still stand.
        $replay = $this->spawnChild('resolve-manual', [
            'refundRef' => $refundRef,
            'actorId'   => $operatorLate,
            'decision'  => $winner,
            'evidence'  => 'evidence://late-replay',
        ]);

        $outReplay = $this->awaitChild($replay, 'R12 late same-decision replay');

        $this->assertTrue($outReplay['ok'] === true, 'R12 replay failed: ' . json_encode($outReplay));
        $this->assertSame($winner, $outReplay['status'], 'The same-decision replay answers the committed state.');

        $caseAfter = db()->table('refund_recovery_cases')->select('resolved_by, evidence_ref, resolution')->where('refund_id', $refundId)->get()->getRowArray();
        $this->assertSame($winnerActor, (int) $caseAfter['resolved_by'], 'The replay did not overwrite the committed actor.');
        $this->assertSame($winnerEvidence, $caseAfter['evidence_ref'], 'The replay did not overwrite the committed evidence.');
        $this->assertSame(1, (int) db()->table('audit_logs')
            ->where('action', 'payment.refund_recovery_resolved')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'The replay duplicated no resolution audit.');
        $this->assertSame($winner === 'processed' ? 1 : 0, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'The replay duplicated no finance event.');

        // R12 extension (P1-FIN-RR-06 — the cross-row verdict check): a
        // previously-resolved row whose recorded verdict CONTRADICTS the
        // terminal refund is never misreported as a successful replay. The
        // inconsistent pair is seeded directly (the legacy/corrupted
        // posture); the locked re-read must refuse BOTH a matching-decision
        // replay (the recovery-case-verdict-conflict) and the opposite
        // decision (the terminal conflict) without touching any stamp.
        $loser = $winner === 'processed' ? 'rejected' : 'processed';

        db()->table('refund_recovery_cases')->where('refund_id', $refundId)->update([
            'resolution' => $loser,
        ]);

        $corruptedStamps = db()->table('refund_recovery_cases')
            ->select('resolved_by, evidence_ref, resolution, resolved_at')
            ->where('refund_id', $refundId)
            ->get()
            ->getRowArray();

        // (a) The matching-decision replay over the inconsistent pair: the
        // typed integrity conflict, never a successful idempotent answer.
        $contradictingReplay = $this->spawnChild('resolve-manual', [
            'refundRef' => $refundRef,
            'actorId'   => $operatorLate,
            'decision'  => $winner,
            'evidence'  => 'evidence://contradictory-replay',
        ]);

        $outContraReplay = $this->awaitChild($contradictingReplay, 'R12 contradictory resolved-row replay');

        $this->assertTrue($outContraReplay['ok'] === true, 'R12 contradictory replay failed: ' . json_encode($outContraReplay));
        $this->assertSame('conflict', $outContraReplay['status'], 'A resolved case disagreeing with the terminal refund is NEVER a successful replay: ' . json_encode($outContraReplay));

        // (b) The opposite decision over the same inconsistent pair: the
        // terminal conflict (the committed terminal refund is never
        // rewritten to follow a late operator).
        $contradictingOpposite = $this->spawnChild('resolve-manual', [
            'refundRef' => $refundRef,
            'actorId'   => $operatorLate,
            'decision'  => $loser,
            'evidence'  => 'evidence://opposite-decision',
        ]);

        $outContraOpposite = $this->awaitChild($contradictingOpposite, 'R12 opposite decision over the inconsistent pair');

        $this->assertTrue($outContraOpposite['ok'] === true, 'R12 opposite decision failed: ' . json_encode($outContraOpposite));
        $this->assertSame('conflict', $outContraOpposite['status'], 'The opposite decision is the typed terminal conflict.');

        // Neither refusal touched ANY stamp: the (inconsistent) resolution,
        // the winner's actor/evidence/timestamp all stand for
        // reconciliation; the refund verdict stands; no new audit/event.
        $stampsAfter = db()->table('refund_recovery_cases')
            ->select('resolved_by, evidence_ref, resolution, resolved_at')
            ->where('refund_id', $refundId)
            ->get()
            ->getRowArray();

        $this->assertSame($corruptedStamps, $stampsAfter, 'No stamp moved through either refusal.');
        $this->assertSame($winner, db()->table('refunds')->select('status')->where('id', $refundId)->get()->getRowArray()['status'], 'The terminal refund stands.');
        $this->assertSame(1, (int) db()->table('audit_logs')
            ->where('action', 'payment.refund_recovery_resolved')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'Neither refusal wrote a resolution audit.');
        $this->assertSame($winner === 'processed' ? 1 : 0, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'Neither refusal appended a finance event.');
    }

    // ----------------------------------------------------------------
    // R13 (P1-FIN-RR-05) — the stored lease token NULL: a stale worker
    // is refused even when NO current owner exists
    // ----------------------------------------------------------------

    public function testAStaleWorkerCannotFinalizeWhenTheStoredLeaseTokenIsNull(): void
    {
        [$buyerId, $orderId, $orderNumber, $attemptId, $txnId] = $this->stagePaidOrderWithVerifiedTransaction('FM-CONC-R13-0000000001');

        $refundRef = 'RF-' . $this->opaque22('r13');

        // The seeded retry metadata is captured ONCE — the assertions compare
        // against the EXACT seeded values, never a recomputed wall clock that
        // drifts a second or two while the child processes run.
        $seededFirstRequestAt = date('Y-m-d H:i:s', time() - 3600);

        $refundId = $this->insertOpenReservation($txnId, $orderId, $buyerId, $refundRef, 2500, [
            'first_provider_request_at' => $seededFirstRequestAt,
            'retry_attempts'            => 1,
            'last_attempt_at'           => $seededFirstRequestAt,
        ]);

        $movementId = 'RFK-' . strtoupper(substr(sha1('refund-' . $refundRef), 0, 17));

        // (1) Worker A claims the lease and HOLDS mid-provider-call.
        $holdA = $this->marker('r13-a-hold');

        $a = $this->spawnChild('retry-refund', [
            'refundRef'          => $refundRef,
            'providerHoldMarker' => $holdA,
            'providerHoldMs'     => 6000,
        ]);

        $this->awaitMarker($holdA, 'R13 worker A holding mid-provider-call');

        $claimA = db()->table('refunds')
            ->select('retry_lease_token, retry_attempts, last_attempt_at')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        $this->assertNotNull($claimA['retry_lease_token'], 'Worker A holds the live claim.');
        $tokenA = (string) $claimA['retry_lease_token'];

        // (2) Simulate lease A's TTL expiry (the race's premise).
        db()->table('refunds')
            ->where('id', $refundId)
            ->update(['retry_lease_expires_at' => date('Y-m-d H:i:s', time() - 60)]);

        // (3) Worker B reclaims with a FRESH token and HOLDS mid-call; it
        // then completes its attempt in the AMBIGUOUS/unresolved posture —
        // the exact RR-05 premise: the movement anchors, the lease
        // legitimately RELEASES (the retry lane may claim again), the
        // refund stays OPEN, and the stored token becomes NULL.
        $holdB = $this->marker('r13-b-hold');

        $b = $this->spawnChild('retry-refund', [
            'refundRef'          => $refundRef,
            'providerHoldMarker' => $holdB,
            'providerHoldMs'     => 2000,
            'gatewayStatus'      => 'unresolved',
            'rawStatus'          => 'PENDING',
        ]);

        $this->awaitMarker($holdB, 'R13 worker B reclaimed and holding mid-provider-call');

        $claimB = db()->table('refunds')
            ->select('retry_lease_token, retry_lease_expires_at, retry_attempts, last_attempt_at')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        $tokenB = (string) $claimB['retry_lease_token'];
        $this->assertNotSame($tokenA, $tokenB, 'Worker B owns a FRESH token.');
        $this->assertNotNull($claimB['retry_lease_expires_at'], 'Token B carries a live expiry while in flight.');
        $this->assertSame((int) $claimA['retry_attempts'] + 1, (int) $claimB['retry_attempts'], 'B bumped its own attempt counter.');

        $outB = $this->awaitChild($b, 'R13 worker B ambiguous completion');

        $this->assertTrue($outB['ok'] === true, 'R13 worker B failed: ' . json_encode($outB));
        $this->assertSame('unresolved', $outB['outcome'], 'B anchored its ambiguous posture, never a terminal guess.');

        $afterB = db()->table('refunds')
            ->select('status, provider_refund_id, retry_lease_token, retry_lease_expires_at, retry_attempts, last_attempt_at')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        // (4) THE RR-05 STATE: the refund stays OPEN with the stored
        // lease token NULL (B released its own lease legitimately).
        $this->assertSame('requested', $afterB['status'], 'The ambiguous posture keeps the reservation open.');
        $this->assertNull($afterB['retry_lease_token'], 'The stored token is NULL — B released its own lease.');
        $this->assertNull($afterB['retry_lease_expires_at']);
        $this->assertSame($movementId, $afterB['provider_refund_id'], 'B anchored the deterministic operation movement.');
        $preA = $afterB;

        // (5) Worker A's LATE provider result: normal finalization with
        // token A against the NULL stored token — REFUSED as stale.
        $outA = $this->awaitChild($a, 'R13 stale worker A conclusion');

        $this->assertTrue($outA['ok'] === true, 'R13 worker A failed: ' . json_encode($outA));
        $this->assertNotSame('retried', $outA['outcome'], 'A stale worker NEVER converges an ownerless open row.');
        $this->assertSame('refused', $outA['outcome'], 'The honest stale answer for a NULL stored token is the refused ownership-lost result (never a fabricated in-progress owner).');
        $this->assertStringContainsString('stale-claim-ownership-lost', (string) $outA['reason'], 'The reason states the ownership-lost posture.');

        // (6) The row remains in its PRE-A state and the lease stays NULL:
        // no movement rewrite, no terminal status, no retry-metadata stomp.
        $afterA = db()->table('refunds')
            ->select('status, provider_refund_id, retry_lease_token, retry_attempts, last_attempt_at, first_provider_request_at')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        $this->assertSame('requested', $afterA['status'], 'A never finalized the open row.');
        $this->assertSame($preA['provider_refund_id'], $afterA['provider_refund_id'], 'No movement write from the stale worker.');
        $this->assertNull($afterA['retry_lease_token'], 'The lease remains NULL — A never re-claimed or fabricated one.');
        $this->assertSame($preA['retry_attempts'], $afterA['retry_attempts'], 'A never stomped the attempt counter.');
        $this->assertSame($preA['last_attempt_at'], $afterA['last_attempt_at'], 'A never stomped the last-attempt stamp.');
        $this->assertSame($seededFirstRequestAt, $afterA['first_provider_request_at'], 'The write-once anchor never moved.');

        // (7) No terminal finalization side effect from A: no finance
        // event, no terminal audit, no order refund mutation. Only B's
        // ambiguous-anchor audit exists.
        $this->assertSame(0, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'A wrote no finance event.');
        $this->assertSame(0, (int) db()->table('audit_logs')
            ->where('action', 'finance.refund_processed')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'A wrote no terminal finalization audit.');
        $this->assertSame(1, (int) db()->table('audit_logs')
            ->where('action', 'payment.refund_unresolved')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'Exactly ONE ambiguous-anchor audit (B\'s) — A wrote none.');
        $this->assertSame('paid', db()->table('orders')->select('status')->where('id', $orderId)->get()->getRowArray()['status'], 'The order was never marked refunded by the stale worker.');

        // (8) The CANONICAL valid path still converges the same operation
        // under its own identity controls: a FRESH claim (worker C, no
        // stale token) GET-verifies the anchored movement and finalizes —
        // the resource carries the operation's OWN amount/currency/capture
        // identity (the R9 resource-scripting pattern).
        $c = $this->spawnChild('retry-refund', [
            'refundRef'              => $refundRef,
            'resourceProviderRefundId' => $movementId,
            'resourceCustomId'       => $refundRef,
            'resourceCaptureId'      => 'ftxn-RX',
            'resourceAmount'        => 2500,
            'resourceCurrency'      => 'USD',
            'resourceStatus'        => 'processed',
            'resourceRawStatus'     => 'COMPLETED',
        ]);

        $outC = $this->awaitChild($c, 'R13 worker C canonical convergence');

        $this->assertTrue($outC['ok'] === true, 'R13 worker C failed: ' . json_encode($outC));
        $this->assertSame('recovered', $outC['outcome'], 'The known-movement recovery converges.');
        $this->assertSame('processed', $outC['status']);

        $final = db()->table('refunds')
            ->select('status, provider_refund_id, retry_lease_token')
            ->where('id', $refundId)
            ->get()
            ->getRowArray();

        $this->assertSame('processed', $final['status'], 'The canonical path converged the SAME operation.');
        $this->assertSame($movementId, $final['provider_refund_id'], 'The ONE movement is the deterministic operation identity.');
        $this->assertNull($final['retry_lease_token'], 'The committed outcome cleared C\'s lease exactly once.');
        $this->assertSame(1, (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults(), 'ONE finance event through the whole stale-ownerless race.');
        $this->assertSame(1, (int) db()->table('audit_logs')
            ->where('action', 'finance.refund_processed')
            ->where('target_type', 'refund')->where('target_id', $refundId)
            ->countAllResults(), 'ONE finalization audit (C\'s).');
        $this->assertSame('partially_refunded', db()->table('orders')->select('status')->where('id', $orderId)->get()->getRowArray()['status'], 'The order mutated to partially_refunded exactly once.');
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

    /**
     * FIN-CP02/F06: a principal holding finance.refunds.process (the
     * 'finance' group) — the manual-resolution operator gate resolves the
     * self-asserted actor against the real RBAC directory on this MySQL
     * lane too.
     */
    private function insertAuthorizedOperator(): int
    {
        $operatorId = $this->insertUser();

        db()->table('auth_groups_users')->insert([
            'user_id'    => $operatorId,
            'group'      => 'finance',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return $operatorId;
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

    /**
     * Deterministic 22-char base62 tail for fixture refs (md5 hex is a
     * base62 subset — the OpaqueId shape without random state).
     */
    private function opaque22(string $seed): string
    {
        return str_pad(substr(md5($seed), 0, 22), 22, '0');
    }

    /**
     * Stage an OPEN refund reservation (requested) with its retry
     * metadata — the shape a lost-response/manual operation leaves.
     *
     * @param array<string, mixed> $metadata
     */
    private function insertOpenReservation(
        int $txnId,
        int $orderId,
        int $actorId,
        string $refundRef,
        int $amountMinor,
        array $metadata = [],
    ): int {
        db()->table('refunds')->insert([
            'refund_ref'             => $refundRef,
            'payment_transaction_id' => $txnId,
            'order_id'               => $orderId,
            'amount_minor'           => $amountMinor,
            'currency'               => 'USD',
            'provider'               => 'fake',
            'reason'                 => 'concurrency retry target',
            'status'                 => $metadata['status'] ?? 'requested',
            'provider_refund_id'    => $metadata['provider_refund_id'] ?? null,
            'actor_id'               => $actorId,
            'first_provider_request_at' => $metadata['first_provider_request_at'] ?? date('Y-m-d H:i:s', time() - 3600),
            'retry_attempts'        => $metadata['retry_attempts'] ?? 1,
            'last_attempt_at'       => $metadata['last_attempt_at'] ?? date('Y-m-d H:i:s', time() - 3600),
            'created_at'            => date('Y-m-d H:i:s', time() - 3600),
            'updated_at'            => date('Y-m-d H:i:s', time() - 3600),
            'processed_at'           => null,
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
