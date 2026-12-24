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
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentTransactionRepository;
use Tests\Support\Payment\InMemoryPaymentWebhookEventRepository;
use Tests\Support\Payment\InMemoryRefundRecoveryCaseRepository;
use Tests\Support\Payment\InMemoryRefundRepository;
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
    // Unknown reference
    // ----------------------------------------------------------------

    public function testAnUnknownReferenceIsRefused(): void
    {
        $outcome = $this->command()->handle('RF-0000000000000000000XX');

        $this->assertSame('refused', $outcome->outcome);
        $this->assertSame('unknown-reference', $outcome->reason);
        $this->assertSame([], $this->gateway->refundCalls);
    }
}
