<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\FinalizeRefundOperation;
use Modules\Payment\Application\Commands\RetryRefundOperation;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch;
use Modules\Payment\Domain\Exceptions\RetryClaimStale;
use Modules\Payment\Domain\Services\RefundRetryPolicy;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalEnvironment;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalOAuthToken;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway;
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentTransactionRepository;
use Tests\Support\Payment\InMemoryPaymentWebhookEventRepository;
use Tests\Support\Payment\InMemoryRefundRecoveryCaseRepository;
use Tests\Support\Payment\InMemoryRefundRepository;
use Tests\Support\Payment\PayPalFakeTransport;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\Payment\SpyOrderStatusMutation;
use Tests\Support\Payment\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Same-operation refund retry tests (P1-RF-02 follow-up — retry &
 * recovery; WP-1; ADR-0034).
 *
 * The state-decision table (spec §3.2) over the in-memory lane:
 *   requested + window open          -> the EXACT POST replay (same
 *                                       reservation, same derived key);
 *   requested + expired window      -> manual case, ZERO provider POST;
 *   requested + undocumented policy  -> manual case, ZERO provider POST;
 *   approved + known movement       -> GET-only recovery, NEVER a POST;
 *   processed/rejected              -> terminal no-op, zero provider I/O;
 *   live lease                       -> typed already-in-progress, no call;
 *   transport timeout               -> reservation stays OPEN, never
 *                                       'rejected', lease released.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RetryRefundOperationTest extends TestCase
{
    private const NOW = '2026-12-24 12:00:00';

    private const ORDER_ID = 5;

    private FakePaymentGateway $gateway;

    private InMemoryPaymentTransactionRepository $transactions;

    private InMemoryRefundRepository $refunds;

    private InMemoryRefundRecoveryCaseRepository $recoveryCases;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private SpyOrderStatusMutation $orderStatus;

    private int $verifiedTransactionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gateway        = new FakePaymentGateway();
        $this->transactions   = new InMemoryPaymentTransactionRepository();
        $this->refunds        = new InMemoryRefundRepository();
        $this->recoveryCases  = new InMemoryRefundRecoveryCaseRepository();
        $this->outbox         = new SpyOutbox();
        $this->audit          = new SpyAuditWriter();
        $this->orderStatus    = new SpyOrderStatusMutation();

        $attemptId = (new \Tests\Support\Payment\InMemoryPaymentAttemptRepository())->insert(
            \Modules\Payment\Domain\Entities\PaymentAttempt::initiate(
                attemptRef: 'PA-' . str_pad(substr(md5('retry-attempt-1'), 0, 22), 22, '0'),
                orderId: self::ORDER_ID,
                provider: 'fake',
                amountMinor: 4500,
                currency: 'USD',
                redirectUrl: '/webhooks/fake/pay-sandbox?ref=retry-1',
                returnUrl: '/account/orders',
                cancelUrl: null,
                idempotencyKey: 'retry-key-1',
                expiresAt: '2026-12-25 12:00:00',
            ),
        );

        $this->verifiedTransactionId = $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-retry-basis',
            providerEventId: 'evt-retry-basis',
            orderId: self::ORDER_ID,
            amountMinor: 4500,
            currency: 'USD',
            verifiedAt: '2026-12-24 11:00:00',
        ));
    }

    private function command(?RefundRetryPolicy $policy = null): RetryRefundOperation
    {
        return new RetryRefundOperation(
            $this->gateway,
            $this->transactions,
            $this->refunds,
            new FinalizeRefundOperation(
                $this->transactions,
                new InMemoryPaymentWebhookEventRepository(),
                $this->refunds,
                $this->recoveryCases,
                $this->orderStatus,
                $this->outbox,
                $this->audit,
                new FixedClock(self::NOW),
            ),
            $this->recoveryCases,
            $policy ?? RefundRetryPolicy::forProvider('paypal'),
            $this->audit,
            new FixedClock(self::NOW),
        );
    }

    /**
     * Seed an OPEN reservation for the verified transaction.
     */
    private function seedOpenReservation(
        string $status = 'requested',
        ?string $providerRefundId = null,
        ?string $firstProviderRequestAt = '2026-12-24 11:30:00',
    ): Refund {
        $refundRef = 'RF-' . str_pad(substr(md5(uniqid('', true)), 0, 22), 22, '0');

        $refundId = $this->refunds->insert(Refund::request(
            refundRef: $refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            amountMinor: 1000,
            currency: 'USD',
            provider: 'fake',
            reason: 'the original operation',
            actorId: 9,
            firstProviderRequestAt: $firstProviderRequestAt,
        ));

        if ($status !== 'requested' || $providerRefundId !== null) {
            $this->refunds->updateStatus(
                $refundId,
                RefundStatus::from($status),
                $providerRefundId,
                $status === 'processed' ? '2026-12-24 11:45:00' : null,
            );
        }

        return $this->refunds->find($refundId) ?? throw new \RuntimeException('seeded reservation vanished');
    }

    // ----------------------------------------------------------------
    // requested + window open: the EXACT replay
    // ----------------------------------------------------------------

    protected function tearDown(): void
    {
        // PM5-REM-02 (the full-suite boundary-lane lesson): the scripted
        // commit-failure lane leaves CI4's transDepth at 1 — a failed
        // transCommit() never decrements the counter, and the
        // commit-ambiguous arm deliberately never claims a rollback (the
        // outcome may have landed; the production process dies at the
        // request boundary instead). In THIS long-lived phpunit process a
        // poisoned depth turns every later AtomicTransaction into a nested
        // no-op BEGIN (no physical rollback) — the PM5-REM-02 boundary
        // lanes then observed rows landing that their audit failure had
        // "rolled back". Close any leaked open transaction after every lane
        // of this class so later lanes keep physical transaction semantics
        // (the PM4 lesson-6 class, observed on the full suite first).
        $db = db_connect();

        while ($db->transDepth > 0) {
            $db->transRollback();
        }

        parent::tearDown();
    }

    public function testRetryReplaysTheExactOperationOntoTheSameReservation(): void
    {
        $seeded = $this->seedOpenReservation();
        $before = $this->refunds->rows;

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('retried', $outcome->outcome);
        $this->assertSame('processed', $outcome->view?->status);

        // The request identity: the SAME refundRef, the SAME derived
        // operation key, the SAME capture, amount, currency.
        $this->assertCount(1, $this->gateway->refundCalls);
        $call = $this->gateway->refundCalls[0];
        $this->assertSame($seeded->refundRef, $call['refund_ref']);
        $this->assertSame('refund-' . $seeded->refundRef, $call['provider_request_id'], 'The key re-derives from the persisted refundRef.');
        $this->assertSame(1000, $call['amount_minor']);
        $this->assertSame('USD', $call['currency']);

        // ONE reservation row — never a second refund row for the retry.
        $this->assertCount(1, $this->refunds->rows);
        $this->assertSame(array_key_first($before), array_key_first($this->refunds->rows), 'The same row id survived the retry.');

        // ONE finance event for the operation (no duplicate from the retry).
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());

        // No manual case on the happy path.
        $this->assertSame([], $this->recoveryCases->rows);
    }

    // ----------------------------------------------------------------
    // Terminal no-ops: zero provider I/O
    // ----------------------------------------------------------------

    public function testTerminalOperationsAnswerTheCommittedViewWithoutProviderIO(): void
    {
        foreach (['processed', 'rejected'] as $terminal) {
            $seeded = $this->seedOpenReservation($terminal, 'RFK-TERM-' . $terminal);

            $outcome = $this->command()->handle($seeded->refundRef);

            $this->assertSame('already-closed', $outcome->outcome, $terminal);
            $this->assertSame($terminal, $outcome->view?->status, $terminal);
        }

        $this->assertSame([], $this->gateway->refundCalls, 'A terminal operation is NEVER re-sent.');
    }

    // ----------------------------------------------------------------
    // approved + known movement: GET-only recovery
    // ----------------------------------------------------------------

    public function testApprovedWithAKnownMovementRecoversByLookupOnlyAndNeverPosts(): void
    {
        $seeded = $this->seedOpenReservation('approved', 'RFK-RECOVER-1');

        $this->gateway->scriptedRefundResources['RFK-RECOVER-1'] = new RefundGatewayResource(
            refundId: 'RFK-RECOVER-1',
            customId: $seeded->refundRef,
            captureId: 'ftxn-retry-basis',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('recovered', $outcome->outcome);
        $this->assertSame('processed', $outcome->view?->status);
        $this->assertSame([], $this->gateway->refundCalls, 'Known movement recovery is GET-only — a POST is NEVER sent.');
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('processed', $row->statusValue());
    }

    // ----------------------------------------------------------------
    // Expired / undocumented retention: manual review, NO POST
    // ----------------------------------------------------------------

    public function testAnExpiredIdempotencyWindowRoutesToManualReviewWithoutAnyPost(): void
    {
        // first provider request 53 days before NOW: outside the 40-day
        // safe replay window of the PayPal policy.
        $seeded = $this->seedOpenReservation('requested', null, '2026-11-01 12:00:00');

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT, $outcome->reason);
        $this->assertSame([], $this->gateway->refundCalls, 'NO automatic POST after the retention window expires.');

        // The durable, operator-visible case; the reservation keeps its cap.
        $this->assertCount(1, $this->recoveryCases->rows);
        $case = reset($this->recoveryCases->rows);
        $this->assertSame($seeded->refundRef, $case->refundRef);
        $this->assertSame(RefundRecoveryCase::STATUS_OPEN, $case->status);

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('requested', $row->statusValue(), 'The reservation still consumes the F-04 cap.');
        $this->assertSame([], $this->outbox->eventNames());
    }

    public function testAnUndocumentedProviderPolicyDisablesAutomaticReplay(): void
    {
        // The FAKE provider documents no retention: replay is NOT
        // guaranteed — a blind POST is impossible.
        $seeded = $this->seedOpenReservation();

        $outcome = $this->command(RefundRetryPolicy::forProvider('fake'))->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT, $outcome->reason);
        $this->assertSame([], $this->gateway->refundCalls);
        $this->assertCount(1, $this->recoveryCases->rows);
    }

    public function testApprovedWithoutAKnownMovementHoldsForReconciliationEvidence(): void
    {
        $seeded = $this->seedOpenReservation('approved', null);

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_MANUAL_HOLD, $outcome->reason);
        $this->assertSame([], $this->gateway->refundCalls, 'An approved operation without a movement id is NEVER assumed to be POSTable.');
    }

    // ----------------------------------------------------------------
    // Lease discipline
    // ----------------------------------------------------------------

    public function testALiveLeaseRejectsASecondCallerWithoutProviderIO(): void
    {
        $seeded = $this->seedOpenReservation();

        // A live claim held by another worker (expires in the future).
        $this->refunds->updateRetryMetadata(
            (int) $seeded->id,
            $seeded->firstProviderRequestAt,
            1,
            '2026-12-24 11:59:00',
            'LEASE-OTHER-WORKER',
            '2026-12-24 12:14:00',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('already-in-progress', $outcome->outcome);
        $this->assertStringContainsString('2026-12-24 12:14:00', (string) $outcome->reason);
        $this->assertSame([], $this->gateway->refundCalls, 'The second caller NEVER reaches the provider.');
    }

    public function testAnExpiredLeaseIsReclaimableWithAFreshToken(): void
    {
        $seeded = $this->seedOpenReservation();

        // An EXPIRED claim (the owning worker died): reclaimable now.
        $this->refunds->updateRetryMetadata(
            (int) $seeded->id,
            $seeded->firstProviderRequestAt,
            2,
            '2026-12-24 11:00:00',
            'LEASE-DEAD-WORKER',
            '2026-12-24 11:15:00', // before NOW
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('retried', $outcome->outcome);
        $this->assertSame(1, count($this->gateway->refundCalls), 'The expired lease was reclaimed and the operation replayed.');

        // The finalizer cleared the lease with the committed outcome.
        $row = $this->refunds->find((int) $seeded->id);
        $this->assertNull($row->retryLeaseToken);
        $this->assertNull($row->retryLeaseExpiresAt);
    }

    // ----------------------------------------------------------------
    // Ambiguous vs definitive provider outcomes
    // ----------------------------------------------------------------

    public function testATransportTimeoutKeepsTheReservationOpenAndNeverRejects(): void
    {
        $seeded = $this->seedOpenReservation();
        $this->gateway->failNextRefund = true;

        try {
            $this->command()->handle($seeded->refundRef);
            $this->fail('The transport failure must surface.');
        } catch (GatewayUnavailable) {
            // surfaced: the ambiguous posture
        }

        $row = $this->refunds->find((int) $seeded->id);

        $this->assertSame('requested', $row->statusValue(), 'A timeout NEVER becomes a rejection.');
        $this->assertSame([], $this->outbox->eventNames(), 'No finance event for an unresolved operation.');

        // The cap is still consumed by the open reservation.
        $this->assertSame(1000, $this->refunds->refundedTotalMinorFor($this->verifiedTransactionId));

        // The lease RELEASED: a later retry can claim the operation again.
        $this->assertNull($row->retryLeaseToken);
    }

    public function testADefinitiveRejectionClosesOnlyTheSameReservationAndReleasesTheCapOnce(): void
    {
        $seeded = $this->seedOpenReservation();
        $this->gateway->scriptedRefundResult = new RefundGatewayResult(
            refundId: 'RFK-REJECTED-1',
            status: 'rejected',
            rawStatus: 'CANCELLED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('retried', $outcome->outcome);
        $this->assertSame('rejected', $outcome->view?->status);

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('rejected', $row->statusValue());
        $this->assertSame(0, $this->refunds->refundedTotalMinorFor($this->verifiedTransactionId), 'The rejection released the reservation exactly once.');
        $this->assertContains('finance.refund_rejected', $this->audit->actions());
    }

    public function testAnUnknownProviderStatusLeavesTheReservationOpenWithTheMovementAnchored(): void
    {
        $seeded = $this->seedOpenReservation();
        $this->gateway->scriptedRefundResult = new RefundGatewayResult(
            refundId: 'RFK-UNRESOLVED-1',
            status: 'unresolved',
            rawStatus: 'SOME_NEW_STATE',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('unresolved', $outcome->outcome);

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('requested', $row->statusValue(), 'An unknown status never releases the reservation.');
        $this->assertSame('RFK-UNRESOLVED-1', $row->providerRefundId, 'The movement id is anchored for the recovery lane.');
        $this->assertContains('payment.refund_unresolved', $this->audit->actions());
        $this->assertSame([], $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // Contradictory resource identity
    // ----------------------------------------------------------------

    public function testAContradictoryResourceRoutesToManualReviewAndNeverSettles(): void
    {
        $seeded = $this->seedOpenReservation('approved', 'RFK-BAD-1');

        $this->gateway->scriptedRefundResources['RFK-BAD-1'] = new RefundGatewayResource(
            refundId: 'RFK-BAD-1',
            customId: $seeded->refundRef,
            captureId: 'ftxn-retry-basis',
            amountMinor: 9999, // CONTRADICTS the reservation's 1000
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY, $outcome->reason);
        $this->assertSame([], $this->gateway->refundCalls);

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('approved', $row->statusValue(), 'A contradictory resource never settles the local row.');
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertCount(1, $this->recoveryCases->rows);
    }

    public function testALookupMissForAKnownMovementKeepsTheReservationOpenForManualReview(): void
    {
        $seeded = $this->seedOpenReservation('requested', 'RFK-GHOST-1');
        // no scripted resource: the provider reports no such movement

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_LOOKUP_UNAVAILABLE, $outcome->reason);
        $this->assertSame([], $this->gateway->refundCalls, 'A 404 on the movement lookup never becomes a POST.');

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('requested', $row->statusValue(), 'A missing resource is NOT proof no refund happened.');
    }

    // ----------------------------------------------------------------
    // P1-FIN-RR-04 — strict provider resource identity on the known
    // movement recovery lane
    // ----------------------------------------------------------------

    public function testAKnownMovementRecoveryWithoutACustomIdCorrelationRoutesToManualReviewWithoutAnyLedgerMutation(): void
    {
        $seeded = $this->seedOpenReservation('approved', 'RFK-NOCUSTOM-1');

        // The provider resource carries NO custom_id: amount, currency,
        // capture all agree — and the correlation is still refused (never
        // an amount-only acceptance).
        $this->gateway->scriptedRefundResources['RFK-NOCUSTOM-1'] = new RefundGatewayResource(
            refundId: 'RFK-NOCUSTOM-1',
            customId: null,
            captureId: 'ftxn-retry-basis',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY, $outcome->reason);

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('approved', $row->statusValue(), 'A missing correlation never converges the row.');
        $this->assertSame([], $this->outbox->eventNames(), 'NO ledger event for an unverified resource.');
        $this->assertCount(1, $this->recoveryCases->rows, 'The durable case owns the disposition.');
    }

    public function testAKnownMovementRecoveryWithAForeignCustomIdIsRefusedForTheOperation(): void
    {
        $seeded = $this->seedOpenReservation('approved', 'RFK-FOREIGN-1');

        // The resource's custom_id belongs to ANOTHER operation — the
        // identity is foreign no matter how well the amounts agree.
        $this->gateway->scriptedRefundResources['RFK-FOREIGN-1'] = new RefundGatewayResource(
            refundId: 'RFK-FOREIGN-1',
            customId: 'RF-' . str_pad(substr(md5('someone-else'), 0, 22), 22, '0'),
            captureId: 'ftxn-retry-basis',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY, $outcome->reason);

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('approved', $row->statusValue(), 'A foreign correlation never converges the row.');
        $this->assertSame('RFK-FOREIGN-1', $row->providerRefundId, 'The recorded movement stays UNVERIFIED — never associated as confirmed.');
        $this->assertSame([], $this->outbox->eventNames(), 'No ledger mutation for an identity mismatch.');
    }

    public function testAKnownMovementRecoveryAnsweringADifferentMovementIdNeverFinalizes(): void
    {
        $seeded = $this->seedOpenReservation('approved', 'RFK-REQUESTED-1');

        // The provider's RESPONSE answers a different movement id than
        // the one requested (the adapter carries the ACTUAL id): the
        // recovery lane refuses before any finalization.
        $this->gateway->scriptedRefundResources['RFK-REQUESTED-1'] = new RefundGatewayResource(
            refundId: 'RFK-ACTUAL-DIFFERENT',
            customId: $seeded->refundRef,
            captureId: 'ftxn-retry-basis',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY, $outcome->reason);

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('approved', $row->statusValue(), 'The row never finalizes on a mismatched movement id.');
        $this->assertSame([], $this->outbox->eventNames());
    }

    public function testAnAmountOnlyCollisionNeverAssociatesAForeignResource(): void
    {
        // TWO same-amount, same-currency operations; the resource looked
        // up for operation 1 carries operation 2's correlation — amount
        // agreement alone must NEVER associate it.
        $seeded = $this->seedOpenReservation('approved', 'RFK-COLLIDE-1');

        $sibling = $this->seedOpenReservation('approved', 'RFK-COLLIDE-2');

        $this->assertSame(1000, $sibling->amountMinor, 'The sibling shares the amount (the collision premise).');

        $this->gateway->scriptedRefundResources['RFK-COLLIDE-1'] = new RefundGatewayResource(
            refundId: 'RFK-COLLIDE-1',
            customId: $sibling->refundRef, // the FOREIGN correlation
            captureId: 'ftxn-retry-basis',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome, 'The foreign correlation is refused — amount agreement is not identity.');

        // The CORRECT correlation recovers the right operation.
        $this->gateway->scriptedRefundResources['RFK-COLLIDE-1'] = new RefundGatewayResource(
            refundId: 'RFK-COLLIDE-1',
            customId: $seeded->refundRef,
            captureId: 'ftxn-retry-basis',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('recovered', $outcome->outcome, 'The exact correlation recovers its own operation.');
        $this->assertSame('processed', $outcome->view?->status);
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames(), 'ONE event for the ONE right operation.');
        $this->assertSame('approved', $this->refunds->find((int) $sibling->id)->statusValue(), 'The sibling stays untouched.');
    }

    public function testTheFinalizerRefusesAConvergingResourceWhoseCustomIdDisagreesWithTheRow(): void
    {
        $seeded = $this->seedOpenReservation('approved', 'RFK-CONTRACT-1');

        $finalizer = new FinalizeRefundOperation(
            $this->transactions,
            new InMemoryPaymentWebhookEventRepository(),
            $this->refunds,
            $this->recoveryCases,
            $this->orderStatus,
            $this->outbox,
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $finalizer->finalize(new FinalizeRefund(
                refundRef: $seeded->refundRef,
                paymentTransactionId: $this->verifiedTransactionId,
                providerRefundId: 'RFK-CONTRACT-1',
                to: RefundStatus::PROCESSED,
                expectedAmountMinor: 1000,
                expectedCurrency: 'USD',
                expectedCustomId: 'RF-' . str_pad(substr(md5('someone-else'), 0, 22), 22, '0'),
                providerCaptureId: 'ftxn-retry-basis',
                origin: 'recovery',
            ));
            $this->fail('A disagreeing custom_id correlation must be refused at the finalization boundary.');
        } catch (RefundCorrelationMismatch $mismatch) {
            $this->assertStringContainsString('custom-id-mismatch', $mismatch->getMessage());
        }

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('approved', $row->statusValue(), 'Nothing converged.');
        $this->assertSame([], $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // The fencing invariant (finalizer level)
    // ----------------------------------------------------------------

    public function testAStaleRetryClaimCannotFinalizeARowOwnedByANewerClaim(): void
    {
        $seeded = $this->seedOpenReservation();

        // A newer worker reclaimed the operation after our lease died.
        $this->refunds->updateRetryMetadata(
            (int) $seeded->id,
            $seeded->firstProviderRequestAt,
            2,
            '2026-12-24 11:58:00',
            'LEASE-NEWER-WORKER',
            '2026-12-24 12:13:00',
        );

        $finalizer = new FinalizeRefundOperation(
            $this->transactions,
            new InMemoryPaymentWebhookEventRepository(),
            $this->refunds,
            $this->recoveryCases,
            $this->orderStatus,
            $this->outbox,
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $finalizer->finalize(new FinalizeRefund(
                refundRef: $seeded->refundRef,
                paymentTransactionId: $this->verifiedTransactionId,
                providerRefundId: 'RFK-STALE-1',
                to: RefundStatus::PROCESSED,
                leaseToken: 'LEASE-STALE-WORKER',
                origin: 'retry',
            ));
            $this->fail('The stale claim must be refused.');
        } catch (RetryClaimStale) {
            // refused
        }

        // The row is untouched — the newer claim still owns it.
        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('requested', $row->statusValue());
        $this->assertSame('LEASE-NEWER-WORKER', $row->retryLeaseToken);
        $this->assertSame([], $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // P1-FIN-RR-05 — strict lease fencing when the stored token is NULL
    // ----------------------------------------------------------------

    public function testAStaleRetryClaimIsRefusedWhenTheStoredLeaseTokenIsNull(): void
    {
        $seeded = $this->seedOpenReservation();

        // The row's lease was legitimately released (a later worker
        // claimed and concluded its own ambiguous attempt): the stored
        // token is NULL — NO current owner. NULL is not ownership for
        // the stale worker's old token.
        $this->refunds->updateRetryMetadata(
            (int) $seeded->id,
            $seeded->firstProviderRequestAt,
            2,
            '2026-12-24 11:59:00',
            null,
            null,
        );

        $rowBefore = $this->refunds->find((int) $seeded->id);
        $auditBefore = count($this->audit->actions());

        $finalizer = new FinalizeRefundOperation(
            $this->transactions,
            new InMemoryPaymentWebhookEventRepository(),
            $this->refunds,
            $this->recoveryCases,
            $this->orderStatus,
            $this->outbox,
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $finalizer->finalize(new FinalizeRefund(
                refundRef: $seeded->refundRef,
                paymentTransactionId: $this->verifiedTransactionId,
                providerRefundId: 'RFK-STALE-NULL-1',
                to: RefundStatus::PROCESSED,
                leaseToken: 'LEASE-STALE-WORKER',
                origin: 'retry',
            ));
            $this->fail('A non-null command token against a NULL stored token must be refused as stale.');
        } catch (RetryClaimStale $stale) {
            $this->assertStringContainsString('no current lease token', $stale->getMessage(), 'The typed failure states the NULL-stored-token shape honestly (never a stringified null token).');
        }

        // The refund remains open and unchanged.
        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('requested', $row->statusValue(), 'The stale worker never converges an ownerless open row.');
        $this->assertNull($row->retryLeaseToken, 'The lease stays NULL — no lease was fabricated or claimed.');
        $this->assertNull($row->providerRefundId, 'No movement was anchored by the stale worker.');
        $this->assertSame($rowBefore->retryAttempts, $row->retryAttempts, 'Retry metadata is never stomped from the stale snapshot.');
        $this->assertSame($rowBefore->lastAttemptAt, $row->lastAttemptAt, 'Last-attempt stands.');
        $this->assertSame($rowBefore->firstProviderRequestAt, $row->firstProviderRequestAt, 'The write-once anchor never moves.');

        // Zero side effects: no order mutation, no outbox event, no audit.
        $this->assertSame([], $this->orderStatus->fullyRefundedOrderIds(), 'Zero order mutations.');
        $this->assertSame([], $this->orderStatus->partiallyRefundedOrderIds(), 'Zero partial-refund order mutations.');
        $this->assertSame([], $this->outbox->eventNames(), 'No refund outbox event from the stale worker.');
        $this->assertSame($auditBefore, count($this->audit->actions()), 'No terminal finalization audit was written.');
    }

    // ----------------------------------------------------------------
    // P1-FIN-RR-01 — lease fencing (stale worker can never mutate the
    // newer owner's state: release, anchor, movement, metadata)
    // ----------------------------------------------------------------

    public function testAStaleReleaseCannotClearANewerWorkersLeaseOrStompItsMetadata(): void
    {
        $seeded = $this->seedOpenReservation();

        // Worker B reclaimed the operation with a FRESH token after A's
        // lease expired, and bumped its own attempt metadata.
        $this->refunds->updateRetryMetadata(
            (int) $seeded->id,
            $seeded->firstProviderRequestAt,
            7,
            '2026-12-24 11:59:30',
            'LEASE-NEWER-WORKER',
            '2026-12-24 12:14:30',
        );

        // Worker A's stale releaseLease() — the compare-and-set with the
        // OLD token must change NOTHING (zero affected rows semantics).
        $released = $this->refunds->releaseLeaseIfOwned((int) $seeded->id, 'LEASE-STALE-WORKER');

        $this->assertFalse($released, 'A stale token NEVER releases the newer worker\'s lease.');

        $row = $this->refunds->find((int) $seeded->id);

        $this->assertSame('LEASE-NEWER-WORKER', $row->retryLeaseToken, 'Token B survives the stale release.');
        $this->assertSame('2026-12-24 12:14:30', $row->retryLeaseExpiresAt, 'Expiry B survives untouched.');
        $this->assertSame(7, $row->retryAttempts, 'The active owner\'s attempt counter is never stomped.');
        $this->assertSame('2026-12-24 11:59:30', $row->lastAttemptAt, 'The active owner\'s last-attempt stands.');
        $this->assertSame($seeded->firstProviderRequestAt, $row->firstProviderRequestAt, 'The write-once anchor never moves.');
    }

    public function testTheOwnersReleaseClearsOnlyTheLeaseColumns(): void
    {
        $seeded = $this->seedOpenReservation();

        // A concluded attempt of the CURRENT owner: the CAS clears the
        // lease and leaves every attempt-metadata field as committed at
        // claim time (never a stale-snapshot rewrite).
        $this->refunds->updateRetryMetadata(
            (int) $seeded->id,
            $seeded->firstProviderRequestAt,
            3,
            '2026-12-24 11:59:00',
            'LEASE-OWNER',
            '2026-12-24 12:14:00',
        );

        $released = $this->refunds->releaseLeaseIfOwned((int) $seeded->id, 'LEASE-OWNER');

        $this->assertTrue($released, 'The current owner releases its own lease.');

        $row = $this->refunds->find((int) $seeded->id);

        $this->assertNull($row->retryLeaseToken);
        $this->assertNull($row->retryLeaseExpiresAt);
        $this->assertSame(3, $row->retryAttempts, 'Attempt metadata survives the lease release.');
        $this->assertSame('2026-12-24 11:59:00', $row->lastAttemptAt);
    }

    public function testAStaleRetryClaimCannotAnchorUnresolvedOntoANewerWorkersRow(): void
    {
        $seeded = $this->seedOpenReservation();

        // Worker B owns the live claim; stale Worker A arrives with an
        // unresolved provider answer carrying its OLD token.
        $this->refunds->updateRetryMetadata(
            (int) $seeded->id,
            $seeded->firstProviderRequestAt,
            2,
            '2026-12-24 11:58:00',
            'LEASE-NEWER-WORKER',
            '2026-12-24 12:13:00',
        );

        $finalizer = new FinalizeRefundOperation(
            $this->transactions,
            new InMemoryPaymentWebhookEventRepository(),
            $this->refunds,
            $this->recoveryCases,
            $this->orderStatus,
            $this->outbox,
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $finalizer->anchorUnresolved(new FinalizeRefund(
                refundRef: $seeded->refundRef,
                paymentTransactionId: $this->verifiedTransactionId,
                providerRefundId: 'RFK-STALE-ANCHOR-1',
                to: RefundStatus::REQUESTED,
                leaseToken: 'LEASE-STALE-WORKER',
                origin: 'retry',
            ));
            $this->fail('The stale anchor must be refused.');
        } catch (RetryClaimStale) {
            // refused — nothing anchored
        }

        $row = $this->refunds->find((int) $seeded->id);

        $this->assertNull($row->providerRefundId, 'A stale worker never anchors a movement.');
        $this->assertSame('LEASE-NEWER-WORKER', $row->retryLeaseToken, 'The newer lease survives.');
        $this->assertNotContains('payment.refund_unresolved', $this->audit->actions(), 'No audit row for a stale anchor.');
        $this->assertSame([], $this->outbox->eventNames());
    }

    public function testAnAnchorCarryingAConflictingMovementIsRefusedNotOverwritten(): void
    {
        $seeded = $this->seedOpenReservation('requested', 'RFK-RECORDED-1');

        $finalizer = new FinalizeRefundOperation(
            $this->transactions,
            new InMemoryPaymentWebhookEventRepository(),
            $this->refunds,
            $this->recoveryCases,
            $this->orderStatus,
            $this->outbox,
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $finalizer->anchorUnresolved(new FinalizeRefund(
                refundRef: $seeded->refundRef,
                paymentTransactionId: $this->verifiedTransactionId,
                providerRefundId: 'RFK-CONFLICTING-2',
                to: RefundStatus::REQUESTED,
                origin: 'retry',
            ));
            $this->fail('A conflicting movement id must be refused.');
        } catch (RefundCorrelationMismatch $mismatch) {
            $this->assertStringContainsString('movement-conflict', $mismatch->getMessage());
        }

        $row = $this->refunds->find((int) $seeded->id);

        $this->assertSame('RFK-RECORDED-1', $row->providerRefundId, 'The recorded movement identity is never replaced.');
        $this->assertNotContains('payment.refund_unresolved', $this->audit->actions());
    }

    public function testAGetRecoveryWithADifferentMovementThanRecordedRoutesToManualReview(): void
    {
        // The row carries movement X; the provider's resource answers a
        // DIFFERENT movement id — finalize()'s movement-conflict guard
        // refuses, the retry lane routes to the durable manual case.
        $seeded = $this->seedOpenReservation('approved', 'RFK-RECORDED-1');

        $this->gateway->scriptedRefundResources['RFK-RECORDED-1'] = new RefundGatewayResource(
            refundId: 'RFK-DIFFERENT-9',
            customId: $seeded->refundRef,
            captureId: 'ftxn-retry-basis',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY, $outcome->reason);

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('approved', $row->statusValue(), 'The row never converges on a conflicting movement.');
        $this->assertSame('RFK-RECORDED-1', $row->providerRefundId, 'The recorded identity stands.');
        $this->assertSame([], $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // P1-FIN-RR-02 — durable manual-review case persistence
    // ----------------------------------------------------------------

    public function testASecondManualRouteAnswersTheVerifiedExistingCase(): void
    {
        $seeded = $this->seedOpenReservation('requested', null, '2026-11-01 12:00:00');

        $first = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $first->outcome);
        $this->assertCount(1, $this->recoveryCases->rows, 'The first route created the ONE case.');
        $this->assertContains('payment.refund_recovery_opened', $this->audit->actions());

        // The second route for the same operation: the UNIQUE (refund_id)
        // anchor fires, the existing row is re-read and VERIFIED (identity
        // + open), and the outcome answers the case that REALLY exists —
        // never a second row, never an unverified assumption.
        $second = $this->command()->handle($seeded->refundRef);

        $this->assertSame('manual-review', $second->outcome);
        $this->assertCount(1, $this->recoveryCases->rows, 'No duplicate case row for one operation.');
        $this->assertContains('payment.refund_recovery_duplicate_verified', $this->audit->actions());
        $this->assertSame(1, count(array_filter(
            $this->audit->actions(),
            static fn (string $action): bool => $action === 'payment.refund_recovery_opened',
        )), 'The opened audit fired exactly once — the duplicate arm never re-opens.');

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('requested', $row->statusValue(), 'The reservation still holds the cap.');
    }

    public function testADatabaseInsertFailureIsASurfacedFailureNeverAManualReviewSuccess(): void
    {
        $seeded = $this->seedOpenReservation('requested', null, '2026-11-01 12:00:00');

        // A CONNECTION-class database failure (errno 2002) — NOT the
        // duplicate-entry shape: it must never masquerade as a duplicate.
        $this->recoveryCases->failNextInsertWith = new \CodeIgniter\Database\Exceptions\DatabaseException(
            'MySQL server has gone away (scripted connection failure)',
            2002,
        );

        try {
            $this->command()->handle($seeded->refundRef);
            $this->fail('The insert failure must surface, never a manual-review success.');
        } catch (\Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed $failure) {
            $this->assertStringContainsString('NOT confirmed', $failure->getMessage());
        }

        $this->assertSame([], $this->recoveryCases->rows, 'No case row stands after the failure.');
        $this->assertNotContains('payment.refund_recovery_opened', $this->audit->actions(), 'No audit claims the case was opened.');
        $this->assertContains('payment.refund_recovery_persist_failed', $this->audit->actions(), 'The failure itself is audited.');

        $row = $this->refunds->find((int) $seeded->id);
        $this->assertSame('requested', $row->statusValue(), 'The reservation stays open — the failure is visible, not converted into a verdict.');
    }

    public function testACommitFailureIsAnExplicitOperationFailure(): void
    {
        $seeded = $this->seedOpenReservation('requested', null, '2026-11-01 12:00:00');

        // The transaction-mechanics arm: the commit attempt itself threw —
        // TransactionFailure carries it; never a duplicate, never success.
        $this->recoveryCases->failNextInsertWith = \Common\Tx\TransactionFailure::commitAmbiguous(
            'refund_recovery_cases#' . $seeded->refundRef,
            new \RuntimeException('commit threw (scripted)'),
        );

        try {
            $this->command()->handle($seeded->refundRef);
            $this->fail('The commit failure must surface.');
        } catch (\Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed) {
            // the explicit failure — the outcome is NOT confirmed
        }

        $this->assertSame([], $this->recoveryCases->rows);
        $this->assertNotContains('payment.refund_recovery_opened', $this->audit->actions());
        $this->assertContains('payment.refund_recovery_persist_failed', $this->audit->actions());
    }

    public function testAForeignKeyViolationIsNeverClassifiedAsADuplicateCase(): void
    {
        $seeded = $this->seedOpenReservation('requested', null, '2026-11-01 12:00:00');

        // errno 1452 — the FK shape that SHARES SQLSTATE 23000 with the
        // duplicate class: the driver-specific classifier must refuse it.
        $this->recoveryCases->failNextInsertWith = new \CodeIgniter\Database\Exceptions\DatabaseException(
            'Cannot add or update a child row: a foreign key constraint fails (scripted FK violation)',
            1452,
        );

        try {
            $this->command()->handle($seeded->refundRef);
            $this->fail('The FK violation must surface as a failure.');
        } catch (\Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed $failure) {
            $this->assertStringContainsString('foreign key', $failure->getMessage());
        }

        $this->assertSame([], $this->recoveryCases->rows, 'No case row stands.');
        $this->assertNotContains('payment.refund_recovery_opened', $this->audit->actions());
        $this->assertNotContains('payment.refund_recovery_duplicate_verified', $this->audit->actions());
        $this->assertContains('payment.refund_recovery_persist_failed', $this->audit->actions());
    }

    public function testADuplicateRowWhoseIdentityDoesNotMatchIsNotAcceptedAsTheCase(): void
    {
        $seeded = $this->seedOpenReservation('requested', null, '2026-11-01 12:00:00');

        // A pre-existing row carrying the SAME refund_id anchor but a
        // FOREIGN refund_ref (the mismatch shape): the unique conflict is
        // real, but the row is NOT this operation's case — refuse.
        $this->recoveryCases->rows[1] = \Modules\Payment\Domain\Entities\RefundRecoveryCase::fromRow([
            'id'                     => 1,
            'refund_id'              => (int) $seeded->id,
            'refund_ref'              => 'RF-SOMEONE-ELSES-OPERATION',
            'payment_transaction_id'  => $this->verifiedTransactionId,
            'order_id'                => self::ORDER_ID,
            'provider'                => 'fake',
            'provider_capture_id'     => null,
            'amount_minor'            => 1000,
            'currency'                => 'USD',
            'reason_code'             => 'retention_expired_unknown_movement',
            'status'                  => 'open',
        ]);

        try {
            $this->command()->handle($seeded->refundRef);
            $this->fail('A mismatched existing row must not be accepted as the duplicate case.');
        } catch (\Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed $failure) {
            $this->assertStringContainsString('could not be VERIFIED', $failure->getMessage());
        }

        $this->assertCount(1, $this->recoveryCases->rows, 'The foreign row stands — never overwritten.');
        $this->assertNotContains('payment.refund_recovery_duplicate_verified', $this->audit->actions());
        $this->assertContains('payment.refund_recovery_persist_failed', $this->audit->actions());
    }

    public function testAnAlreadyResolvedExistingCaseIsAConflictNeverANewSuccess(): void
    {
        $seeded = $this->seedOpenReservation('requested', null, '2026-11-01 12:00:00');

        // The existing case is already RESOLVED while the reservation is
        // still open — inconsistent state: route to reconciliation, never
        // a fresh manual-review success.
        $this->recoveryCases->rows[1] = \Modules\Payment\Domain\Entities\RefundRecoveryCase::fromRow([
            'id'                     => 1,
            'refund_id'              => (int) $seeded->id,
            'refund_ref'              => $seeded->refundRef,
            'payment_transaction_id'  => $this->verifiedTransactionId,
            'order_id'                => self::ORDER_ID,
            'provider'                => 'fake',
            'provider_capture_id'     => null,
            'amount_minor'            => 1000,
            'currency'                => 'USD',
            'reason_code'             => 'retention_expired_unknown_movement',
            'status'                  => 'resolved',
            'resolution'              => 'processed',
            'resolved_by'             => 9,
            'evidence_ref'            => 'evidence-1',
            'resolved_at'             => '2026-12-24 11:00:00',
        ]);

        try {
            $this->command()->handle($seeded->refundRef);
            $this->fail('A resolved case under an open reservation must refuse.');
        } catch (\Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed $failure) {
            $this->assertStringContainsString('RESOLVED', $failure->getMessage());
        }

        $this->assertNotContains('payment.refund_recovery_duplicate_verified', $this->audit->actions());
        $this->assertContains('payment.refund_recovery_persist_failed', $this->audit->actions());
    }

    // ----------------------------------------------------------------
    // Unknown reference
    // ----------------------------------------------------------------

    public function testAnUnknownReferenceIsRefused(): void
    {
        $outcome = $this->command()->handle('RF-0000000000000000000XX');

        $this->assertSame('refused', $outcome->outcome);
        $this->assertSame('unknown-reference', $outcome->reason);
        $this->assertSame([], $this->gateway->refundCalls);
    }

    // ----------------------------------------------------------------
    // P2-RR-09 — PayPal refund recovery must PROVE the original capture
    // ----------------------------------------------------------------

    /** Seed an OPEN paypal reservation with a KNOWN movement against a paypal verified transaction. */
    private function seedPaypalKnownMovementReservation(string $providerRefundId, string $status = 'requested'): Refund
    {
        $attemptId = (new \Tests\Support\Payment\InMemoryPaymentAttemptRepository())->insert(
            \Modules\Payment\Domain\Entities\PaymentAttempt::initiate(
                attemptRef: 'PA-' . str_pad(substr(md5('paypal-' . $providerRefundId), 0, 22), 22, '0'),
                orderId: self::ORDER_ID,
                provider: 'paypal',
                amountMinor: 4500,
                currency: 'USD',
                redirectUrl: '/webhooks/fake/pay-sandbox?ref=paypal-1',
                returnUrl: '/account/orders',
                cancelUrl: null,
                idempotencyKey: 'paypal-key-' . substr(md5($providerRefundId), 0, 8),
                expiresAt: '2026-12-25 12:00:00',
            ),
        );

        $txnId = $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'paypal',
            providerTxnId: 'ftxn-paypal-cap',
            providerEventId: 'evt-paypal-cap',
            orderId: self::ORDER_ID,
            amountMinor: 4500,
            currency: 'USD',
            verifiedAt: '2026-12-24 11:00:00',
        ));

        $refundRef = 'RF-' . str_pad(substr(md5($providerRefundId), 0, 22), 22, '0');

        $refundId = $this->refunds->insert(Refund::request(
            refundRef: $refundRef,
            paymentTransactionId: $txnId,
            orderId: self::ORDER_ID,
            amountMinor: 1000,
            currency: 'USD',
            provider: 'paypal',
            reason: 'the original operation',
            actorId: 9,
            firstProviderRequestAt: '2026-12-24 11:30:00',
        ));

        $this->refunds->updateStatus($refundId, RefundStatus::from($status), $providerRefundId, null);

        return $this->refunds->findByReference($refundRef) ?? throw new \RuntimeException('seeded paypal reservation vanished');
    }

    private function paypalCommand(\Modules\Payment\Domain\Contracts\PaymentGatewayInterface $gateway): RetryRefundOperation
    {
        return new RetryRefundOperation(
            $gateway,
            $this->transactions,
            $this->refunds,
            new FinalizeRefundOperation(
                $this->transactions,
                new InMemoryPaymentWebhookEventRepository(),
                $this->refunds,
                $this->recoveryCases,
                $this->orderStatus,
                $this->outbox,
                $this->audit,
                new FixedClock(self::NOW),
            ),
            $this->recoveryCases,
            RefundRetryPolicy::forProvider('paypal'),
            $this->audit,
            new FixedClock(self::NOW),
        );
    }

    public function testAPayPalRecoveryWithoutACaptureIdentityRoutesToDurableManualReviewNotFinalization(): void
    {
        $seeded  = $this->seedPaypalKnownMovementReservation('RFK-P2RR09-1');
        $gateway = new \Tests\Support\Payment\ScriptedStatusGateway('paypal');
        $gateway->refundResourceScript['RFK-P2RR09-1'] = new RefundGatewayResource(
            refundId: 'RFK-P2RR09-1',
            customId: $seeded->refundRef,
            captureId: null, // the missing up link: the resource CANNOT prove the original capture
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->paypalCommand($gateway)->handle($seeded->refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame('capture_identity_missing', $outcome->reason, 'The durable manual-review reason is the stable capture_identity_missing code.');

        // The durable case: open, provider-specific reason, no capture asserted.
        $this->assertCount(1, $this->recoveryCases->rows);
        $case = \reset($this->recoveryCases->rows);
        $this->assertSame(RefundRecoveryCase::REASON_CAPTURE_IDENTITY_MISSING, $case->reasonCode);
        $this->assertSame((int) $seeded->id, (int) $case->refundId);
        $this->assertNull($case->providerCaptureId, 'No capture is guessed onto the case.');

        // NOTHING finalized: the row stays OPEN with its recorded movement,
        // the lease released, zero order mutation, zero outbox events.
        $row = $this->refunds->findByReference($seeded->refundRef) ?? throw new \RuntimeException('row vanished');
        $this->assertSame('requested', $row->statusValue());
        $this->assertSame('RFK-P2RR09-1', $row->providerRefundId, 'The recorded movement identity stands.');
        $this->assertNull($row->retryLeaseToken, 'The manual-review outcome released the lease.');

        $this->assertSame([], $this->outbox->eventNames(), 'No finance.refund_processed event — no Finance ledger booking may follow.');
        $this->assertSame([], $this->orderStatus->calls, 'No order mutation.');
        $this->assertContains('payment.refund_recovery_opened', $this->audit->actions());
    }

    public function testAPayPalRecoveryWithTheExactCaptureIdentityCompletesThroughTheCanonicalFinalizer(): void
    {
        $seeded  = $this->seedPaypalKnownMovementReservation('RFK-P2RR09-2');
        $gateway = new \Tests\Support\Payment\ScriptedStatusGateway('paypal');
        $gateway->refundResourceScript['RFK-P2RR09-2'] = new RefundGatewayResource(
            refundId: 'RFK-P2RR09-2',
            customId: $seeded->refundRef,
            captureId: 'ftxn-paypal-cap', // the EXACT original capture of the locked transaction
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->paypalCommand($gateway)->handle($seeded->refundRef);

        $this->assertSame('recovered', $outcome->outcome);
        $this->assertSame('processed', $outcome->view?->status);

        $row = $this->refunds->findByReference($seeded->refundRef) ?? throw new \RuntimeException('row vanished');
        $this->assertSame('processed', $row->statusValue());
        $this->assertSame('RFK-P2RR09-2', $row->providerRefundId);
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
        $this->assertSame([], $this->recoveryCases->rows, 'No manual case on the proven-identity recovery.');
    }

    public function testAPayPalRecoveryWithAForeignCaptureIdentityIsRefusedNotFinalized(): void
    {
        $seeded  = $this->seedPaypalKnownMovementReservation('RFK-P2RR09-3');
        $gateway = new \Tests\Support\Payment\ScriptedStatusGateway('paypal');
        $gateway->refundResourceScript['RFK-P2RR09-3'] = new RefundGatewayResource(
            refundId: 'RFK-P2RR09-3',
            customId: $seeded->refundRef,
            captureId: 'ftxn-FOREIGN-cap', // a DIFFERENT capture than the locked transaction's
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->paypalCommand($gateway)->handle($seeded->refundRef);

        // The finalizer's capture-mismatch refusal routes to the durable
        // manual-review case — no terminal transition, no outbox event.
        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame(RefundRecoveryCase::REASON_RESOURCE_CONTRADICTORY, \reset($this->recoveryCases->rows)->reasonCode);

        $row = $this->refunds->findByReference($seeded->refundRef) ?? throw new \RuntimeException('row vanished');
        $this->assertSame('requested', $row->statusValue(), 'A foreign capture never finalizes the operation.');
        $this->assertSame([], $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // P2-FIN-RR-11 — the REAL adapter parser at the recovery boundary
    // ----------------------------------------------------------------

    /** Build the real PayPal adapter over the scripted fake transport with one refund-resource answer. */
    private function realPaypalGatewayWithResource(string $movementId, string $refundRef, array $links): PayPalPaymentGateway
    {
        $transport = new PayPalFakeTransport();
        $transport->queueJson(200, ['access_token' => 'token-rr11-unit', 'expires_in' => 3600]);
        $transport->queueJson(200, [
            'id'        => $movementId,
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => $refundRef,
            'links'     => $links,
        ]);

        $environment = new PayPalEnvironment(
            'https://api-m.sandbox.paypal.com',
            'client-id-rr11-unit',
            'client-secret-rr11-unit',
            'webhook-id-rr11-unit',
        );
        $clock = new FixedClock(self::NOW);

        return new PayPalPaymentGateway(
            $environment,
            $transport,
            new PayPalOAuthToken($environment, $transport, $clock),
            $clock,
        );
    }

    public function testTheRealAdapterParserTreatsRootRelativeAndHttpDowngradeUpLinksAsMissingIdentity(): void
    {
        foreach ([
            'RFK-P2RR11-U1' => '/v2/payments/captures/ftxn-paypal-cap',
            'RFK-P2RR11-U2' => 'http://api-m.sandbox.paypal.com/v2/payments/captures/ftxn-paypal-cap',
        ] as $movementId => $href) {
            $seeded  = $this->seedPaypalKnownMovementReservation($movementId);
            $gateway = $this->realPaypalGatewayWithResource($movementId, $seeded->refundRef, [
                ['rel' => 'up', 'href' => $href],
            ]);

            $outcome = $this->paypalCommand($gateway)->handle($seeded->refundRef);

            $this->assertSame('manual-review', $outcome->outcome, $href);
            $this->assertSame('capture_identity_missing', $outcome->reason, $href);
            $this->assertSame([], $this->outbox->eventNames(), $href);

            $row = $this->refunds->findByReference($seeded->refundRef) ?? throw new \RuntimeException('row vanished');
            $this->assertNull($row->retryLeaseToken, $href . ': the attempt lease was released.');
        }
    }

    public function testANonPayPalRecoveryWithoutACaptureIdentityStillConverges(): void
    {
        // The policy is provider-specific: a provider whose contract does
        // NOT require the original-capture proof (the fake) still converges
        // with a resource that carries no capture id — the PayPal
        // requirement is never imposed blindly on every provider.
        $seeded = $this->seedOpenReservation('approved', 'RFK-NONPP-CAP-1');

        $this->gateway->scriptedRefundResources['RFK-NONPP-CAP-1'] = new RefundGatewayResource(
            refundId: 'RFK-NONPP-CAP-1',
            customId: $seeded->refundRef,
            captureId: null,
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->command()->handle($seeded->refundRef);

        $this->assertSame('recovered', $outcome->outcome);
        $this->assertSame('processed', $outcome->view?->status);
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
        $this->assertSame([], $this->recoveryCases->rows);
    }
}
