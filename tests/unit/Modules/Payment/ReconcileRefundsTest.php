<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\FinalizeRefundOperation;
use Modules\Payment\Application\Commands\ReconcileRefunds;
use Modules\Payment\Application\Commands\ResolveRefundManually;
use Modules\Payment\Application\Commands\RetryRefundOperation;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Entities\RefundRecoveryCase;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Services\RefundRetryPolicy;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
use Tests\Support\Payment\InMemoryPaymentTransactionRepository;
use Tests\Support\Payment\InMemoryPaymentWebhookEventRepository;
use Tests\Support\Payment\InMemoryRefundRecoveryCaseRepository;
use Tests\Support\Payment\InMemoryRefundRepository;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\Payment\SpyOrderStatusMutation;
use Tests\Support\Payment\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Refund reconciliation scan + manual resolution tests (P1-RF-02
 * follow-up — retry & recovery; WP-3).
 *
 * The SCAN walks the OPEN reservations through the SAME §3.2 state table
 * as the retry command (the counts and the provider-I-O discipline are
 * the contract); DRY-RUN classifies without ANY provider call; the
 * MANUAL RESOLUTION closes an open recovery case with the operator's
 * actor + evidence, converging the SAME reservation through the
 * canonical finalizer — never another provider refund.
 *
 * @covers PAY-007 P1-RF-02
 */
final class ReconcileRefundsTest extends TestCase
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

    /** FIN-CP02/F06: the authorized principal the manual resolutions act through. */
    private int $operatorId;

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
        $this->operatorId      = self::stageAuthorizedOperator();

        $attemptId = (new InMemoryPaymentAttemptRepository())->insert(
            \Modules\Payment\Domain\Entities\PaymentAttempt::initiate(
                attemptRef: 'PA-' . str_pad(substr(md5('reconcile-attempt-1'), 0, 22), 22, '0'),
                orderId: self::ORDER_ID,
                provider: 'fake',
                amountMinor: 4500,
                currency: 'USD',
                redirectUrl: '/webhooks/fake/pay-sandbox?ref=rec-1',
                returnUrl: '/account/orders',
                cancelUrl: null,
                idempotencyKey: 'reconcile-key-1',
                expiresAt: '2026-12-25 12:00:00',
            ),
        );

        $this->verifiedTransactionId = $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-reconcile-basis',
            providerEventId: 'evt-reconcile-basis',
            orderId: self::ORDER_ID,
            amountMinor: 4500,
            currency: 'USD',
            verifiedAt: '2026-12-24 11:00:00',
        ));
    }

    private function retryCommand(): RetryRefundOperation
    {
        return new RetryRefundOperation(
            $this->gateway,
            $this->transactions,
            $this->refunds,
            $this->finalizer(),
            $this->recoveryCases,
            RefundRetryPolicy::forProvider('paypal'),
            $this->audit,
            new FixedClock(self::NOW),
        );
    }

    /**
     * FIN-CP02/F06: stage a principal holding finance.refunds.process
     * (the 'finance' group) — the manual-resolution operator gate
     * resolves the self-asserted actor against the REAL RBAC directory.
     */
    private static function stageAuthorizedOperator(): int
    {
        $suffix = bin2hex(random_bytes(4));

        db()->table('users')->insert([
            'username' => 'fin_op_' . $suffix,
            'status'   => 'active',
            'active'   => 1,
        ]);

        $operatorId = (int) db()->insertID();

        db()->table('auth_groups_users')->insert([
            'user_id'    => $operatorId,
            'group'      => 'finance',
            'created_at' => '2026-12-24 12:00:00',
        ]);

        return $operatorId;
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

    private function scan(bool $dryRun = false): ReconcileRefunds
    {
        return new ReconcileRefunds(
            $this->refunds,
            $this->recoveryCases,
            $this->retryCommand(),
            RefundRetryPolicy::forProvider('paypal'),
            new FixedClock(self::NOW),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function seedReservation(array $overrides = []): Refund
    {
        $refundRef = 'RF-' . str_pad(substr(md5(uniqid('', true)), 0, 22), 22, '0');

        $refundId = $this->refunds->insert(Refund::request(
            refundRef: $refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            amountMinor: 1000,
            currency: 'USD',
            provider: 'fake',
            reason: 'scan target',
            actorId: 9,
            firstProviderRequestAt: $overrides['first_provider_request_at'] ?? '2026-12-24 11:30:00',
        ));

        if (($overrides['status'] ?? 'requested') !== 'requested' || ($overrides['provider_refund_id'] ?? null) !== null) {
            $this->refunds->updateStatus(
                $refundId,
                RefundStatus::from((string) ($overrides['status'] ?? 'requested')),
                $overrides['provider_refund_id'] ?? null,
                null,
            );
        }

        return $this->refunds->find($refundId) ?? throw new \RuntimeException('seeded reservation vanished');
    }

    // ----------------------------------------------------------------
    // The scan: dry-run classifies without ANY provider I/O
    // ----------------------------------------------------------------

    public function testTheDryRunScanClassifiesWithoutAnyProviderCallOrStateChange(): void
    {
        $this->seedReservation(['provider_refund_id' => 'RFK-SCAN-KNOWN', 'status' => 'approved']);
        $this->seedReservation([]); // unknown movement, fresh window -> retryable
        $this->seedReservation(['first_provider_request_at' => '2026-11-01 12:00:00']); // expired -> manual

        $result = $this->scan(true)->reconcile(50, true);

        $this->assertSame(3, $result->scanned);
        $this->assertSame(1, $result->lookupConfirmed, 'A known movement is GET-reconcilable.');
        $this->assertSame(1, $result->retryable, 'An unknown movement inside the window is replayable.');
        $this->assertSame(1, $result->manualReviewHeld, 'An expired window routes to manual review.');

        // ZERO provider I/O and ZERO state change in dry-run.
        $this->assertSame([], $this->gateway->refundCalls);
        $this->assertSame([], $this->gateway->scriptedRefundResources);
        $this->assertSame([], $this->recoveryCases->rows, 'Dry-run never opens cases.');
        $this->assertTrue($result->dryRun);
    }

    // ----------------------------------------------------------------
    // The live scan: GET-recovery + manual case + counts
    // ----------------------------------------------------------------

    public function testTheLiveScanRecoversKnownMovementsAndOpensManualCases(): void
    {
        $known = $this->seedReservation(['provider_refund_id' => 'RFK-SCAN-1', 'status' => 'requested']);
        $expired = $this->seedReservation(['first_provider_request_at' => '2026-11-01 12:00:00']);

        $this->gateway->scriptedRefundResources['RFK-SCAN-1'] = new RefundGatewayResource(
            refundId: 'RFK-SCAN-1',
            customId: $known->refundRef,
            captureId: 'ftxn-reconcile-basis',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $result = $this->scan()->reconcile(50);

        $this->assertSame(2, $result->scanned);
        $this->assertSame(1, $result->lookupConfirmed);
        $this->assertSame(1, $result->resolved, 'The known movement converged through the scan.');
        $this->assertSame(1, $result->manualReviewHeld);
        $this->assertSame(0, $result->failed);

        $this->assertSame('processed', $this->refunds->find((int) $known->id)->statusValue());
        $this->assertSame([], $this->gateway->refundCalls, 'The scan NEVER posts on the GET-recovery path.');

        $case = $this->recoveryCases->findForRefund((int) $expired->id);
        $this->assertNotNull($case, 'The expired window opened the durable manual case.');
        $this->assertSame('requested', $this->refunds->find((int) $expired->id)->statusValue());
    }

    public function testAScanTransportFailureIsCountedAndTheScanMovesOn(): void
    {
        $a = $this->seedReservation([]);
        $b = $this->seedReservation([]);

        // The first open row's replay fails at transport; the scan
        // continues to the second row.
        $this->gateway->failNextRefund = true;

        $result = $this->scan()->reconcile(50);

        $this->assertSame(2, $result->scanned);
        $this->assertSame(1, $result->failed, 'The transport failure is counted, not fatal.');
        $this->assertSame(1, $result->resolved, 'The second row still converged.');
        $this->assertSame('requested', $this->refunds->find((int) $a->id)->statusValue(), 'The failed row stays open.');
        $this->assertSame('processed', $this->refunds->find((int) $b->id)->statusValue());
    }

    // ----------------------------------------------------------------
    // Manual resolution
    // ----------------------------------------------------------------

    public function testAManualResolutionClosesTheCaseAndConvergesTheSameReservation(): void
    {
        $seeded = $this->seedReservation([]);

        // The expired-window posture opened the case.
        $caseId = $this->recoveryCases->insert(RefundRecoveryCase::open(
            refundId: (int) $seeded->id,
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            provider: 'fake',
            providerCaptureId: 'ftxn-reconcile-basis',
            amountMinor: 1000,
            currency: 'USD',
            reasonCode: RefundRecoveryCase::REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT,
        ));

        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        $view = $resolution->handle($seeded->refundRef, $this->operatorId, 'processed', 'evidence://paypal-history/ABC-99');

        $this->assertSame('processed', $view->status);

        // The SAME reservation converged — no second row, one finance event.
        $this->assertSame('processed', $this->refunds->find((int) $seeded->id)->statusValue());
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
        $this->assertSame([], $this->gateway->refundCalls, 'Manual resolution NEVER issues a provider call.');

        // The case closed with actor + evidence + disposition.
        $case = $this->recoveryCases->find($caseId);
        $this->assertSame('resolved', $case->status);
        $this->assertSame('processed', $case->resolution);
        $this->assertSame($this->operatorId, $case->resolvedBy);
        $this->assertSame('evidence://paypal-history/ABC-99', $case->evidenceRef);
        $this->assertNotNull($case->resolvedAt);

        $this->assertContains('payment.refund_recovery_resolved', $this->audit->actions());
    }

    public function testAManualRejectionReleasesTheReservationCap(): void
    {
        $seeded = $this->seedReservation([]);

        $this->recoveryCases->insert(RefundRecoveryCase::open(
            refundId: (int) $seeded->id,
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            provider: 'fake',
            providerCaptureId: null,
            amountMinor: 1000,
            currency: 'USD',
            reasonCode: RefundRecoveryCase::REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT,
        ));

        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        $view = $resolution->handle($seeded->refundRef, $this->operatorId, 'rejected', 'evidence://no-movement-found');

        $this->assertSame('rejected', $view->status);
        $this->assertSame(0, $this->refunds->refundedTotalMinorFor($this->verifiedTransactionId), 'The manual rejection released the cap exactly once.');
        $this->assertSame([], $this->outbox->eventNames(), 'No finance event for a rejected operation.');
    }

    public function testAManualResolutionRequiresAnOpenCaseAndAnEvidenceReference(): void
    {
        $seeded = $this->seedReservation([]);

        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        // no case at all -> refused
        try {
            $resolution->handle($seeded->refundRef, $this->operatorId, 'processed', 'evidence://x');
            $this->fail('A resolution without a recovery case must be refused.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('carries no recovery case', $refused->getMessage());
        }

        // a case + an empty evidence reference -> refused
        $this->recoveryCases->insert(RefundRecoveryCase::open(
            refundId: (int) $seeded->id,
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            provider: 'fake',
            providerCaptureId: null,
            amountMinor: 1000,
            currency: 'USD',
            reasonCode: RefundRecoveryCase::REASON_MANUAL_HOLD,
        ));

        try {
            $resolution->handle($seeded->refundRef, $this->operatorId, 'processed', '  ');
            $this->fail('An empty evidence reference must be refused.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('evidence reference', $refused->getMessage());
        }
    }

    // ----------------------------------------------------------------
    // FIN-CP02/F06 — the operator gate: the self-asserted actor is an
    // AUTHORIZED PRINCIPAL or the resolution is refused fail-closed
    // ----------------------------------------------------------------

    public function testAnUnknownOperatorIdIsRefusedFailClosedWithAnAuditedRefusal(): void
    {
        $seeded = $this->seedReservation([]);
        $this->recoveryCases->insert(RefundRecoveryCase::open(
            refundId: (int) $seeded->id,
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            provider: 'fake',
            providerCaptureId: null,
            amountMinor: 1000,
            currency: 'USD',
            reasonCode: RefundRecoveryCase::REASON_MANUAL_HOLD,
        ));

        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $resolution->handle($seeded->refundRef, 999999, 'processed', 'evidence://x');
            $this->fail('A self-asserted id that names no principal must be refused.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('not an authorized principal', $refused->getMessage());
        }

        $this->assertContains('payment.manual_resolution_refused_unauthorized', $this->audit->actions(), 'The refusal is audited (the ops-visible refusal trail).');
        $this->assertNotContains('payment.refund_recovery_resolved', $this->audit->actions(), 'No resolution happened.');
        $this->assertSame([], $this->outbox->eventNames(), 'No finance event moved.');
        $this->assertNotEquals('processed', $this->refunds->find((int) $seeded->id)->statusValue(), 'The refund reservation never moved.');
    }

    public function testAKnownOperatorWithoutThePermissionIsRefusedFailClosed(): void
    {
        // A principal that exists but carries only the buyer group.
        $suffix = bin2hex(random_bytes(4));

        db()->table('users')->insert([
            'username' => 'buyer_op_' . $suffix,
            'status'   => 'active',
            'active'   => 1,
        ]);

        $buyerOperatorId = (int) db()->insertID();

        db()->table('auth_groups_users')->insert([
            'user_id'    => $buyerOperatorId,
            'group'      => 'buyer',
            'created_at' => '2026-12-24 12:00:00',
        ]);

        $seeded = $this->seedReservation([]);
        $this->recoveryCases->insert(RefundRecoveryCase::open(
            refundId: (int) $seeded->id,
            refundRef: $seeded->refundRef,
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            provider: 'fake',
            providerCaptureId: null,
            amountMinor: 1000,
            currency: 'USD',
            reasonCode: RefundRecoveryCase::REASON_MANUAL_HOLD,
        ));

        $resolution = new ResolveRefundManually(
            $this->transactions,
            $this->refunds,
            $this->recoveryCases,
            $this->finalizer(),
            $this->audit,
            new FixedClock(self::NOW),
        );

        try {
            $resolution->handle($seeded->refundRef, $buyerOperatorId, 'processed', 'evidence://x');
            $this->fail('A principal without finance.refunds.process must be refused.');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('not an authorized principal', $refused->getMessage());
        }

        $this->assertContains('payment.manual_resolution_refused_unauthorized', $this->audit->actions());
        $this->assertSame([], $this->outbox->eventNames());
    }
}
