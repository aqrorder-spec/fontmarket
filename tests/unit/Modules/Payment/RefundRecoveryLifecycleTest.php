<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\FinalizeRefundOperation;
use Modules\Payment\Application\Commands\ResolveRefundManually;
use Modules\Payment\Application\Commands\RetryRefundOperation;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Application\DTO\RetryRefundOutcome;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch;
use Modules\Payment\Domain\Services\RefundRetryPolicy;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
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
 * Refund recovery-case lifecycle consistency tests (P1-FIN-RR-03,
 * financial P1 remediation): the refund's terminal state and the
 * recovery case's resolution can never diverge — every terminal
 * finalization resolves the OPEN case in the SAME commit (webhook,
 * retry, recovery, manual), a non-terminal posture keeps it open, the
 * first committed operator decision is final (a late caller never
 * overwrites it), and the same-decision replay duplicates nothing.
 *
 * @covers PAY-007 P1-FIN-RR-03
 */
final class RefundRecoveryLifecycleTest extends TestCase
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
                attemptRef: 'PA-' . str_pad(substr(md5('lifecycle-attempt-1'), 0, 22), 22, '0'),
                orderId: self::ORDER_ID,
                provider: 'fake',
                amountMinor: 4500,
                currency: 'USD',
                redirectUrl: '/webhooks/fake/pay-sandbox?ref=lifecycle-1',
                returnUrl: '/account/orders',
                cancelUrl: null,
                idempotencyKey: 'lifecycle-key-1',
                expiresAt: '2026-12-25 12:00:00',
            ),
        );

        $this->verifiedTransactionId = $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-lifecycle-basis',
            providerEventId: 'evt-lifecycle-basis',
            orderId: self::ORDER_ID,
            amountMinor: 4500,
            currency: 'USD',
            verifiedAt: '2026-12-24 11:00:00',
        ));
    }

    private function finalizer(): FinalizeRefundOperation
    {
        return new FinalizeRefundOperation(
            $this->transactions,
            new InMemoryPaymentWebhookEventRepository(),
            $this->refunds,
            $this->recoveryCases,
            $this->orderStatus,
            $this->outbox,
            $this->audit,
            new FixedClock(self::NOW),
        );
    }

    /** Seed an OPEN reservation + its OPEN recovery case. */
    private function seedOpenCase(string $status = 'requested', ?string $providerRefundId = null): Refund
    {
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
            firstProviderRequestAt: '2026-12-24 11:30:00',
        ));

        if ($status !== 'requested' || $providerRefundId !== null) {
            $this->refunds->updateStatus(
                $refundId,
                RefundStatus::from($status),
                $providerRefundId,
                $status === 'processed' ? '2026-12-24 11:45:00' : null,
            );
        }

        $this->recoveryCases->insert(RefundRecoveryCase::open(
            refundId: $refundId,
            refundRef: $refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            provider: 'fake',
            providerCaptureId: 'ftxn-lifecycle-basis',
            amountMinor: 1000,
            currency: 'USD',
            reasonCode: RefundRecoveryCase::REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT,
        ));

        return $this->refunds->find($refundId) ?? throw new \RuntimeException('seeded reservation vanished');
    }

    private function caseOf(int $refundId): RefundRecoveryCase
    {
        $case = $this->recoveryCases->findForRefund($refundId);

        return $case ?? throw new \RuntimeException('seeded case vanished');
    }

    // ----------------------------------------------------------------
    // Test A — webhook finalization closes the recovery case
    // ----------------------------------------------------------------

    public function testAWebhookFinalizationClosesTheOpenCaseAsProcessed(): void
    {
        $seeded = $this->seedOpenCase();

        $view = $this->finalizer()->finalize(new FinalizeRefund(
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            providerRefundId: 'RFK-LIFE-WEBHOOK-1',
            to: RefundStatus::PROCESSED,
            expectedAmountMinor: 1000,
            expectedCurrency: 'USD',
            origin: 'webhook',
        ));

        $this->assertSame('processed', $view->status);

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::STATUS_RESOLVED, $case->status, 'The case resolved with the refund.');
        $this->assertSame(RefundRecoveryCase::RESOLUTION_PROCESSED, $case->resolution, 'The case resolution mirrors the refund verdict.');
        $this->assertNull($case->resolvedBy, 'An automatic convergence carries no operator stamp.');
        $this->assertStringStartsWith('auto:webhook', (string) $case->evidenceRef);
        $this->assertContains('payment.refund_recovery_resolved', $this->audit->actions(), 'The resolution is audited.');
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // Test B — retry finalization closes the recovery case
    // ----------------------------------------------------------------

    public function testARetryFinalizationClosesTheOpenCaseAsProcessed(): void
    {
        $seeded = $this->seedOpenCase();

        // The retry worker's claim is the row's LIVE lease (P1-FIN-RR-05:
        // a retry-origin finalization is fenced against the stored token —
        // the claim the RetryRefundOperation boundary would have committed).
        $this->refunds->updateRetryMetadata(
            (int) $seeded->id,
            $seeded->firstProviderRequestAt,
            1,
            '2026-12-24 11:59:00',
            'LEASE-LIFE-1',
            '2026-12-24 12:14:00',
        );

        $view = $this->finalizer()->finalize(new FinalizeRefund(
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            providerRefundId: 'RFK-LIFE-RETRY-1',
            to: RefundStatus::PROCESSED,
            leaseToken: 'LEASE-LIFE-1',
            origin: 'retry',
        ));

        $this->assertSame('processed', $view->status);

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::STATUS_RESOLVED, $case->status);
        $this->assertSame(RefundRecoveryCase::RESOLUTION_PROCESSED, $case->resolution);
        $this->assertStringStartsWith('auto:retry', (string) $case->evidenceRef);
    }

    // ----------------------------------------------------------------
    // Test C — rejected finalization closes the case as rejected
    // ----------------------------------------------------------------

    public function testARejectedFinalizationClosesTheOpenCaseAsRejected(): void
    {
        $seeded = $this->seedOpenCase();

        $view = $this->finalizer()->finalize(new FinalizeRefund(
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            providerRefundId: 'RFK-LIFE-REJECT-1',
            to: RefundStatus::REJECTED,
            origin: 'webhook',
        ));

        $this->assertSame('rejected', $view->status);

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::STATUS_RESOLVED, $case->status);
        $this->assertSame(RefundRecoveryCase::RESOLUTION_REJECTED, $case->resolution, 'A rejected refund resolves the case as rejected.');
    }

    // ----------------------------------------------------------------
    // Test D — non-terminal results keep the case open
    // ----------------------------------------------------------------

    public function testANonTerminalFinalizationKeepsTheCaseOpen(): void
    {
        $seeded = $this->seedOpenCase();

        $this->finalizer()->finalize(new FinalizeRefund(
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            providerRefundId: 'RFK-LIFE-APPROVED-1',
            to: RefundStatus::APPROVED,
            origin: 'webhook',
        ));

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::STATUS_OPEN, $case->status, 'An approved (non-terminal) refund keeps the case open.');
    }

    public function testTheUnresolvedAnchorKeepsTheCaseOpen(): void
    {
        $seeded = $this->seedOpenCase();

        $this->finalizer()->anchorUnresolved(new FinalizeRefund(
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            providerRefundId: 'RFK-LIFE-UNRESOLVED-1',
            to: RefundStatus::REQUESTED,
            origin: 'retry',
        ));

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::STATUS_OPEN, $case->status, 'The unresolved posture keeps the case open.');
    }

    // ----------------------------------------------------------------
    // Test F — a stale caller cannot overwrite the committed decision
    // ----------------------------------------------------------------

    public function testALateOperatorWithADifferentDecisionCannotOverwrite(): void
    {
        $seeded = $this->seedOpenCase();

        // Operator A resolved the case (processed) and the refund converged.
        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        $resolution->handle($seeded->refundRef, 101, 'processed', 'evidence://operator-a');

        $committed = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::RESOLUTION_PROCESSED, $committed->resolution);
        $this->assertSame(101, $committed->resolvedBy);
        $this->assertSame('evidence://operator-a', $committed->evidenceRef);

        // Operator B arrives LATE with the OPPOSITE decision: refused —
        // the committed decision and its stamps stand.
        try {
            $resolution->handle($seeded->refundRef, 202, 'rejected', 'evidence://operator-b');
            $this->fail('A late contradicting decision must be refused.');
        } catch (RefundCorrelationMismatch $mismatch) {
            $this->assertStringContainsString('terminal', $mismatch->getMessage());
        }

        $after = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::RESOLUTION_PROCESSED, $after->resolution, 'The committed resolution stands.');
        $this->assertSame(101, $after->resolvedBy, 'The committed actor stands.');
        $this->assertSame('evidence://operator-a', $after->evidenceRef, 'The committed evidence stands.');
        $this->assertSame('processed', $this->refunds->find((int) $seeded->id)->statusValue(), 'The terminal refund stands.');
    }

    public function testALateCallerCannotOverwriteAResolvedCaseOnAnOpenRefund(): void
    {
        $seeded = $this->seedOpenCase();

        // A converging lane resolved the case WITHOUT the refund moving
        // (the exact §F shape: caller A read the case; caller B resolved
        // it; caller A continues with a different decision).
        $this->recoveryCases->resolveIfOpen(
            (int) $this->caseOf((int) $seeded->id)->id,
            RefundRecoveryCase::RESOLUTION_PROCESSED,
            55,
            'evidence://winner',
            self::NOW,
        );

        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $resolution->handle($seeded->refundRef, 202, 'rejected', 'evidence://late-caller');
            $this->fail('The late different decision must be refused.');
        } catch (RefundCorrelationMismatch $mismatch) {
            $this->assertStringContainsString('case-conflict', $mismatch->getMessage());
        }

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::RESOLUTION_PROCESSED, $case->resolution);
        $this->assertSame(55, $case->resolvedBy);
        $this->assertSame('evidence://winner', $case->evidenceRef);
        $this->assertSame('requested', $this->refunds->find((int) $seeded->id)->statusValue(), 'The refund was never rewritten by the late caller.');
    }

    // ----------------------------------------------------------------
    // Test G — the same decision replay duplicates nothing
    // ----------------------------------------------------------------

    public function testTheSameDecisionReplayIsAnIdempotentNoOp(): void
    {
        $seeded = $this->seedOpenCase();

        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        $first = $resolution->handle($seeded->refundRef, 101, 'processed', 'evidence://operator-a');
        $this->assertSame('processed', $first->status);

        $resolvedAudits = count(array_filter(
            $this->audit->actions(),
            static fn (string $action): bool => $action === 'payment.refund_recovery_resolved',
        ));
        $this->assertSame(1, $resolvedAudits, 'ONE resolution audit for the first decision.');
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());

        // The same decision again: idempotent — no second audit, no second
        // event, no overwritten stamps.
        $second = $resolution->handle($seeded->refundRef, 303, 'processed', 'evidence://operator-replay');

        $this->assertSame('processed', $second->status);

        $this->assertSame(1, count(array_filter(
            $this->audit->actions(),
            static fn (string $action): bool => $action === 'payment.refund_recovery_resolved',
        )), 'The replay duplicated no resolution audit.');
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames(), 'The replay duplicated no finance event.');

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(101, $case->resolvedBy, 'The FIRST operator stamps stand.');
        $this->assertSame('evidence://operator-a', $case->evidenceRef);
    }

    // ----------------------------------------------------------------
    // The terminal refund decision policy (§D)
    // ----------------------------------------------------------------

    public function testAnOperatorVerdictMatchingTheTerminalStatusIsIdempotent(): void
    {
        $seeded = $this->seedOpenCase('processed', 'RFK-LIFE-TERM-1');

        // The reservation is terminal; the case still OPEN (the legacy
        // inconsistency shape): the operator's agreeing verdict closes the
        // case with THEIR stamps and changes nothing else.
        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        $view = $resolution->handle($seeded->refundRef, 101, 'processed', 'evidence://agreeing');

        $this->assertSame('processed', $view->status, 'The committed terminal status answers.');

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::STATUS_RESOLVED, $case->status, 'The legacy open case healed.');
        $this->assertSame(101, $case->resolvedBy);
        $this->assertSame('evidence://agreeing', $case->evidenceRef);
        $this->assertSame([], $this->outbox->eventNames(), 'No finance event for an idempotent heal.');
    }

    public function testAnOperatorVerdictContradictingTheTerminalStatusIsRefused(): void
    {
        $seeded = $this->seedOpenCase('processed', 'RFK-LIFE-TERM-2');

        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $resolution->handle($seeded->refundRef, 202, 'rejected', 'evidence://contradicting');
            $this->fail('A contradicting verdict against a terminal refund must be refused.');
        } catch (RefundCorrelationMismatch $mismatch) {
            $this->assertStringContainsString('terminal-conflict', $mismatch->getMessage());
        }

        $this->assertSame('processed', $this->refunds->find((int) $seeded->id)->statusValue(), 'The terminal refund is never rewritten.');
        $this->assertSame(RefundRecoveryCase::STATUS_OPEN, $this->caseOf((int) $seeded->id)->status, 'The case stays for reconciliation.');
    }

    public function testTheFinalizerRefusesAContradictingVerdictOnATerminalRow(): void
    {
        $seeded = $this->seedOpenCase('processed', 'RFK-LIFE-TERM-3');

        try {
            $this->finalizer()->finalize(new FinalizeRefund(
                refundRef: $seeded->refundRef,
                paymentTransactionId: $this->verifiedTransactionId,
                providerRefundId: 'RFK-LIFE-TERM-3',
                to: RefundStatus::REJECTED,
                origin: 'retry',
            ));
            $this->fail('A contradicting convergence onto a terminal row must be refused.');
        } catch (RefundCorrelationMismatch $mismatch) {
            $this->assertStringContainsString('terminal-verdict-conflict', $mismatch->getMessage());
        }

        $this->assertSame('processed', $this->refunds->find((int) $seeded->id)->statusValue());
        $this->assertSame(RefundRecoveryCase::STATUS_OPEN, $this->caseOf((int) $seeded->id)->status, 'Nothing converged, nothing resolved.');
    }

    public function testAMatchingConvergenceHealsALegacyOpenCaseIdempotently(): void
    {
        $seeded = $this->seedOpenCase('processed', 'RFK-LIFE-TERM-4');

        // A converging lane answers the SAME verdict as the committed row:
        // the legacy open case heals with the row's own committed verdict.
        $view = $this->finalizer()->finalize(new FinalizeRefund(
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            providerRefundId: 'RFK-LIFE-TERM-4',
            to: RefundStatus::PROCESSED,
            origin: 'retry',
        ));

        $this->assertSame('processed', $view->status);

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::STATUS_RESOLVED, $case->status, 'The legacy open case healed.');
        $this->assertSame(RefundRecoveryCase::RESOLUTION_PROCESSED, $case->resolution);
        $this->assertSame([], $this->outbox->eventNames(), 'No second finance event from the no-op heal.');
    }

    // ----------------------------------------------------------------
    // The retry lane E2E: the retry's own finalization closes the case
    // ----------------------------------------------------------------

    public function testTheRetryOperationClosesTheCaseThroughItsOwnConvergence(): void
    {
        $seeded = $this->seedOpenCase();

        $retry = new RetryRefundOperation(
            $this->gateway,
            $this->transactions,
            $this->refunds,
            $this->finalizer(),
            $this->recoveryCases,
            RefundRetryPolicy::forProvider('paypal'),
            $this->audit,
            new FixedClock(self::NOW),
        );

        $outcome = $retry->handle($seeded->refundRef);

        $this->assertSame(RetryRefundOutcome::RETRIED, $outcome->outcome);

        $case = $this->caseOf((int) $seeded->id);
        $this->assertSame(RefundRecoveryCase::STATUS_RESOLVED, $case->status, 'The retry convergence closed the case.');
        $this->assertSame(RefundRecoveryCase::RESOLUTION_PROCESSED, $case->resolution);
    }
}
