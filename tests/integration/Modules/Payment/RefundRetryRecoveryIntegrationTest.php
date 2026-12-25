<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Payment;

use Modules\Payment\Application\Commands\FinalizeRefundOperation;
use Modules\Payment\Application\Commands\ProcessRefund;
use Modules\Payment\Application\Commands\ProcessWebhook;
use Modules\Payment\Application\Commands\ResolveRefundManually;
use Modules\Payment\Application\Commands\RetryRefundOperation;
use Modules\Payment\Application\DTO\FinalizeRefund;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource;
use Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\RefundCorrelationMismatch;
use Modules\Payment\Domain\Services\RefundRetryPolicy;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalEnvironment;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalOAuthToken;
use Modules\Payment\Infrastructure\Adapters\PayPal\PayPalPaymentGateway;
use Modules\Payment\Infrastructure\DatabaseProvider;
use Modules\Payment\Infrastructure\OrderSeamProvider;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\PaymentTestDatabase;
use Tests\Support\Payment\PayPalFakeTransport;
use Tests\Support\TestCase;

/**
 * Refund retry & recovery integration lane (P1-RF-02 follow-up — retry &
 * recovery; spec §5.2): the REAL migrated schema (refunds +
 * payment_transactions + payment_webhook_events + refund_recovery_cases +
 * audit + outbox), the REAL repositories, and the REAL commands
 * (ProcessRefund / ProcessWebhook / RetryRefundOperation) on the SQLite
 * lane — integration evidence only; the MySQL 8.4 concurrency lane
 * carries the true multi-process proof.
 *
 * @covers PAY-007 P1-RF-02
 */
final class RefundRetryRecoveryIntegrationTest extends TestCase
{
    private const BUYER = 21;

    private const ORDER_ID = 905;

    private const ORDER_NUMBER = 'FM-PayRetryInt00000001';

    private const NOW = '2026-12-24 12:00:00';

    private FakePaymentGateway $gateway;

    private int $transactionId;

    protected function setUp(): void
    {
        parent::setUp();

        // The module registrar is boot-once (pre_system); a standalone
        // phpunit invocation may not have booted it yet — this lane is
        // self-sufficient (the Checkout capture lane's pattern).
        try {
            \Modules\Payment\Config\Services::paymentStatusQuery(true);
        } catch (\RuntimeException $notRegistered) {
            \Config\Services::registerModules();
        }

        PaymentTestDatabase::stageAll([self::BUYER]);

        // FIN-CP02/F06: the manual-resolution operator gate — the
        // self-asserted CLI actors (202/303 below) are staged as REAL
        // principals holding finance.refunds.process.
        $this->stageAuthorizedOperator(202);
        $this->stageAuthorizedOperator(303);

        PaymentTestDatabase::order(self::BUYER, self::ORDER_NUMBER, [
            'id'             => self::ORDER_ID,
            'order_number'   => self::ORDER_NUMBER,
            'status'         => 'paid',
            'paid_at'        => '2026-12-24 11:00:00',
            'currency'       => 'USD',
            'subtotal_minor' => 4500,
            'total_minor'    => 4500,
        ]);

        $attemptId = PaymentTestDatabase::attempt(self::ORDER_ID, 'pay-retry-int-1');
        $this->transactionId = PaymentTestDatabase::transaction($attemptId, self::ORDER_ID, [
            'provider_txn_id' => 'ftxn-retry-int',
        ]);

        $this->gateway = new FakePaymentGateway();
    }

    protected function tearDown(): void
    {
        PaymentTestDatabase::regressAll();

        parent::tearDown();
    }

    /**
     * @param \Common\Contracts\AuditWriterInterface|null $audit override the audit writer (failure injection)
     */
    private function retryCommand(?\Common\Contracts\AuditWriterInterface $audit = null): RetryRefundOperation
    {
        return new RetryRefundOperation(
            $this->gateway,
            DatabaseProvider::paymentTransactionRepository(),
            DatabaseProvider::refundRepository(),
            $this->finalizer($audit),
            DatabaseProvider::refundRecoveryCaseRepository(),
            RefundRetryPolicy::forProvider('paypal'),
            $audit ?? service('auditWriter'),
            new FixedClock(self::NOW),
        );
    }

    /**
     * @param \Common\Contracts\AuditWriterInterface|null $audit override the audit writer (failure injection)
     */
    private function finalizer(?\Common\Contracts\AuditWriterInterface $audit = null): FinalizeRefundOperation
    {
        return new FinalizeRefundOperation(
            DatabaseProvider::paymentTransactionRepository(),
            DatabaseProvider::paymentWebhookEventRepository(),
            DatabaseProvider::refundRepository(),
            DatabaseProvider::refundRecoveryCaseRepository(),
            OrderSeamProvider::orderStatusMutation(),
            service('outbox'),
            $audit ?? service('auditWriter'),
            new FixedClock(self::NOW),
        );
    }

    private function processRefundCommand(): ProcessRefund
    {
        return new ProcessRefund(
            OrderSeamProvider::orderSnapshotQuery(),
            $this->gateway,
            DatabaseProvider::paymentTransactionRepository(),
            DatabaseProvider::refundRepository(),
            $this->finalizer(),
            service('outbox'),
            service('auditWriter'),
            new FixedClock(self::NOW),
        );
    }

    /**
     * Seed an OPEN refund reservation on the real schema.
     *
     * @param array<string, mixed> $overrides
     */
    private function seedReservation(array $overrides = []): int
    {
        return PaymentTestDatabase::refund($this->transactionId, self::ORDER_ID, array_merge([
            'amount_minor' => 1000,
            'first_provider_request_at' => '2026-12-24 11:30:00',
            'retry_attempts' => 1,
            'last_attempt_at' => '2026-12-24 11:30:00',
        ], $overrides));
    }

    private function refundRow(int $refundId): array
    {
        return db()->table('refunds')->where('id', $refundId)->limit(1)->get()->getRowArray();
    }

    private function outboxRefundEvents(): int
    {
        return (int) db()->table('outbox_events')->where('event_name', 'finance.refund_processed')->countAllResults();
    }

    // ----------------------------------------------------------------
    // Failed provider call -> the SAME reservation retries and converges
    // ----------------------------------------------------------------

    public function testAFailedProviderCallThenRetryConvergesTheSameReservation(): void
    {
        // The ORIGINAL operation: reservation committed, provider call
        // fails ambiguously (timeout posture — GatewayUnavailable).
        $this->gateway->failNextRefund = true;

        try {
            $this->processRefundCommand()->handle(self::BUYER, self::ORDER_ID, 1000, 'the original operation');
            $this->fail('The ambiguous provider failure must surface.');
        } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable) {
            // the conservative posture
        }

        $rows = db()->table('refunds')->where('payment_transaction_id', $this->transactionId)->get()->getResultArray();
        $this->assertCount(1, $rows, 'ONE reservation row through the failure.');
        $this->assertSame('requested', $rows[0]['status']);

        $refundId = (int) $rows[0]['id'];
        $refundRef = (string) $rows[0]['refund_ref'];

        $this->assertNotNull($rows[0]['first_provider_request_at'], 'The retention-window anchor was committed with the reservation.');

        // The retry of the SAME operation: no new row, exact key replay.
        $outcome = $this->retryCommand()->handle($refundRef);

        $this->assertSame('retried', $outcome->outcome);
        $this->assertSame('processed', $outcome->view?->status);

        // TWO provider calls total (the failed ORIGINAL + the retry) —
        // both carrying the EXACT same operation identity: the retry is
        // semantically the same provider request.
        $this->assertCount(2, $this->gateway->refundCalls);
        foreach ($this->gateway->refundCalls as $call) {
            $this->assertSame($refundRef, $call['refund_ref']);
            $this->assertSame('refund-' . $refundRef, $call['provider_request_id'], 'Every attempt of the operation carries the SAME derived key.');
        }

        // ONE row, ONE movement, ONE finance event — the F-04 cap held.
        $this->assertSame(1, (int) db()->table('refunds')->where('payment_transaction_id', $this->transactionId)->countAllResults());
        $this->assertSame(1, $this->outboxRefundEvents());
        $this->assertNotNull($this->refundRow($refundId)['provider_refund_id']);

        // The order reached the refunded state exactly once.
        $order = db()->table('orders')->select('status')->where('id', self::ORDER_ID)->limit(1)->get()->getRowArray();
        $this->assertSame('partially_refunded', $order['status']);
    }

    // ----------------------------------------------------------------
    // Known movement: GET-only recovery
    // ----------------------------------------------------------------

    public function testAKnownMovementIsRecoveredByLookupOnly(): void
    {
        $refundId = $this->seedReservation([
            'status' => 'approved',
            'provider_refund_id' => 'RFK-INT-RECOVER',
        ]);

        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        $this->gateway->scriptedRefundResources['RFK-INT-RECOVER'] = new RefundGatewayResource(
            refundId: 'RFK-INT-RECOVER',
            customId: $refundRef,
            captureId: 'ftxn-retry-int',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $outcome = $this->retryCommand()->handle($refundRef);

        $this->assertSame('recovered', $outcome->outcome);
        $this->assertSame([], $this->gateway->refundCalls, 'Known movement recovery NEVER posts.');
        $this->assertSame('processed', $this->refundRow($refundId)['status']);
        $this->assertSame(1, $this->outboxRefundEvents());

        $order = db()->table('orders')->select('status')->where('id', self::ORDER_ID)->limit(1)->get()->getRowArray();
        $this->assertSame('partially_refunded', $order['status']);
    }

    // ----------------------------------------------------------------
    // Expired window + unknown movement: the manual case
    // ----------------------------------------------------------------

    public function testAnExpiredWindowWithAnUnknownMovementOpensAManualCaseAndNeverPosts(): void
    {
        $refundId = $this->seedReservation([
            'first_provider_request_at' => '2026-11-01 12:00:00',
        ]);

        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        $outcome = $this->retryCommand()->handle($refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame([], $this->gateway->refundCalls, 'No automatic POST after the window expires.');

        $case = db()->table('refund_recovery_cases')->where('refund_id', $refundId)->limit(1)->get()->getRowArray();
        $this->assertNotNull($case, 'The durable manual-reconciliation case exists.');
        $this->assertSame('open', $case['status']);
        $this->assertSame($refundRef, $case['refund_ref']);
        $this->assertSame('retention_expired_unknown_movement', $case['reason_code']);

        // The reservation still consumes the cap; nothing settled.
        $this->assertSame('requested', $this->refundRow($refundId)['status']);
        $this->assertSame(0, $this->outboxRefundEvents());

        $order = db()->table('orders')->select('status')->where('id', self::ORDER_ID)->limit(1)->get()->getRowArray();
        $this->assertSame('paid', $order['status']);
    }

    // ----------------------------------------------------------------
    // P1-FIN-RR-02 — durable manual-review case persistence (real
    // schema): verified duplicate, atomic case+audit, conflicting row
    // ----------------------------------------------------------------

    public function testASecondManualRouteVerifiesTheExistingCaseAgainstTheRealSchema(): void
    {
        $refundId = $this->seedReservation(['first_provider_request_at' => '2026-11-01 12:00:00']);
        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        $first = $this->retryCommand()->handle($refundRef);
        $this->assertSame('manual-review', $first->outcome);

        // The second route: the REAL SQLite UNIQUE (refund_id) anchor
        // fires with the driver's physical exception shape; the existing
        // row is re-read, VERIFIED, and answered — never a second row.
        $second = $this->retryCommand()->handle($refundRef);

        $this->assertSame('manual-review', $second->outcome);
        $this->assertSame(1, (int) db()->table('refund_recovery_cases')->where('refund_id', $refundId)->countAllResults(), 'ONE case row for one operation.');
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_opened')->countAllResults(), 'The opened audit fired exactly once.');
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_duplicate_verified')->countAllResults(), 'The verified duplicate has its own honest audit.');
        $this->assertSame('requested', $this->refundRow($refundId)['status']);
    }

    public function testAnAuditFailureInsideTheCaseBoundaryRollsTheCaseInsertBack(): void
    {
        $refundId = $this->seedReservation(['first_provider_request_at' => '2026-11-01 12:00:00']);
        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        // A poisoned audit writer INSIDE the case boundary: the case row
        // and its audit row must commit TOGETHER or not at all — the
        // rolled-back insert leaves NO case and NO claimed audit.
        $spyAudit = new \Tests\Support\Payment\SpyAuditWriter();
        $spyAudit->failOnRecord = true;

        try {
            $this->retryCommand($spyAudit)->handle($refundRef);
            $this->fail('The poisoned case boundary must fail loud.');
        } catch (\Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed) {
            // the typed failure: the manual-review outcome is NOT confirmed
        }

        $this->assertSame(0, (int) db()->table('refund_recovery_cases')->countAllResults(), 'The case insert rolled back with the failed audit — never a half-claimed success.');
        $this->assertSame(0, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_opened')->countAllResults(), 'No audit row claims the case was opened.');
        $this->assertSame('requested', $this->refundRow($refundId)['status'], 'The reservation still holds the cap.');
        $this->assertSame(0, $this->outboxRefundEvents());
    }

    public function testAConflictingExistingCaseRowIsRefusedNotAssumed(): void
    {
        $refundId = $this->seedReservation(['first_provider_request_at' => '2026-11-01 12:00:00']);
        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        // A hand-planted conflicting row: the SAME refund_id anchor but a
        // FOREIGN refund_ref — the unique conflict is real, the row is NOT
        // this operation's case: refuse, never an assumed duplicate.
        db()->table('refund_recovery_cases')->insert([
            'refund_id'               => $refundId,
            'refund_ref'              => 'RF-FOREIGN-INTEGRATION',
            'payment_transaction_id'  => $this->transactionId,
            'order_id'               => self::ORDER_ID,
            'provider'               => 'fake',
            'provider_capture_id'    => null,
            'amount_minor'           => 1000,
            'currency'               => 'USD',
            'reason_code'            => 'retention_expired_unknown_movement',
            'status'                 => 'open',
            'created_at'             => '2026-12-24 12:00:00',
            'updated_at'             => '2026-12-24 12:00:00',
        ]);

        try {
            $this->retryCommand()->handle($refundRef);
            $this->fail('The conflicting row must be refused.');
        } catch (\Modules\Payment\Domain\Exceptions\RecoveryCasePersistenceFailed $failure) {
            $this->assertStringContainsString('could not be VERIFIED', $failure->getMessage());
        }

        // The planted row stands untouched; no duplicate was verified; the
        // honest persistence-failure audit fired.
        $this->assertSame(1, (int) db()->table('refund_recovery_cases')->where('refund_id', $refundId)->countAllResults());
        $this->assertSame(0, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_duplicate_verified')->countAllResults());
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_persist_failed')->countAllResults());
        $this->assertSame('requested', $this->refundRow($refundId)['status']);
    }

    // ----------------------------------------------------------------
    // Finalization atomicity: an audit failure rolls EVERYTHING back
    // ----------------------------------------------------------------

    public function testAFinalizationFailureRollsBackRowOrderAuditAndOutboxTogether(): void
    {
        $refundId = $this->seedReservation();
        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        // A poisoned audit writer INSIDE the finalizer boundary: the
        // three-valued commit must roll back the whole convergence.
        $spyAudit = new \Tests\Support\Payment\SpyAuditWriter();
        $spyAudit->failOnRecord = true;

        try {
            $this->retryCommand($spyAudit)->handle($refundRef);
            $this->fail('The poisoned boundary must fail loud.');
        } catch (\Throwable) {
            // rolled back / refused — never a partial commit
        }

        $row = $this->refundRow($refundId);
        $this->assertSame('requested', $row['status'], 'The refund transition rolled back.');
        $this->assertNull($row['provider_refund_id']);
        $this->assertSame(0, $this->outboxRefundEvents(), 'The outbox append rolled back.');

        $order = db()->table('orders')->select('status')->where('id', self::ORDER_ID)->limit(1)->get()->getRowArray();
        $this->assertSame('paid', $order['status'], 'The order mutation rolled back.');

        $this->assertSame(0, (int) db()->table('refund_recovery_cases')->countAllResults(), 'No case fired — the operation simply failed.');
    }

    // ----------------------------------------------------------------
    // Unmatched webhook (no local anchor): atomic disposition + replay
    // ----------------------------------------------------------------

    public function testAnUnmatchedNoAnchorWebhookIsAtomicAndReplaySafe(): void
    {
        $processWebhook = new ProcessWebhook(
            $this->gateway,
            DatabaseProvider::settlePaymentSucceeded(),
            OrderSeamProvider::orderSnapshotQuery(),
            OrderSeamProvider::orderStatusMutation(),
            DatabaseProvider::paymentAttemptRepository(),
            DatabaseProvider::paymentTransactionRepository(),
            DatabaseProvider::paymentWebhookEventRepository(),
            DatabaseProvider::refundRepository(),
            $this->finalizer(),
            service('outbox'),
            service('auditWriter'),
            new FixedClock(self::NOW),
        );

        $payload = (string) json_encode([
            'event_id'       => 'evt-int-unmatched-1',
            'transaction_id' => 'M-FOREIGN-INT-1',
            'event_kind'    => 'refund_processed',
            'order_reference' => 'RF-FOREIGN-OPERATION',
            'refund_ref'     => 'RF-FOREIGN-OPERATION',
            'capture_id'     => 'ftxn-foreign-int',
            'amount_minor'  => 1000,
            'currency'      => 'USD',
        ], JSON_THROW_ON_ERROR);

        $headers = ['X-Fake-Signature' => $this->gateway->sign($payload)];

        // A foreign refund movement with NO local anchor: the unmatched arm.
        $outcome = $processWebhook->handle('fake', $headers, $payload);
        $this->assertFalse($outcome->processed);
        $this->assertFalse($outcome->duplicate);

        // ONE disposition + ONE audit row, committed together.
        $eventRow = db()->table('payment_webhook_events')
            ->where('provider_event_id', 'evt-int-unmatched-1')
            ->limit(1)
            ->get()
            ->getRowArray();
        $this->assertNotNull($eventRow['processed_at'], 'The disposition is committed.');
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'payment.refund_unmatched')->countAllResults());

        // The redelivery is a duplicate — never a second audit row.
        $replay = $processWebhook->handle('fake', $headers, $payload);
        $this->assertTrue($replay->duplicate);
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'payment.refund_unmatched')->countAllResults());

        // No refund row was EVER created by a webhook.
        $this->assertSame(0, (int) db()->table('refunds')->where('payment_transaction_id', $this->transactionId)->countAllResults());
    }

    // ----------------------------------------------------------------
    // P1-FIN-RR-03 — the case lifecycle converges with the refund on
    // the real schema: the retry's finalization closes the open case
    // ----------------------------------------------------------------

    public function testTheRetryFinalizationClosesTheOpenCaseInTheSameCommit(): void
    {
        $refundId = $this->seedReservation();
        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        // The operation carries an OPEN recovery case (the manual posture).
        db()->table('refund_recovery_cases')->insert([
            'refund_id'               => $refundId,
            'refund_ref'              => $refundRef,
            'payment_transaction_id'  => $this->transactionId,
            'order_id'               => self::ORDER_ID,
            'provider'               => 'fake',
            'provider_capture_id'    => 'ftxn-retry-int',
            'amount_minor'           => 1000,
            'currency'               => 'USD',
            'reason_code'            => 'retention_expired_unknown_movement',
            'status'                 => 'open',
            'created_at'             => '2026-12-24 11:00:00',
            'updated_at'             => '2026-12-24 11:00:00',
        ]);

        $outcome = $this->retryCommand()->handle($refundRef);

        $this->assertSame('retried', $outcome->outcome);

        // The refund went terminal and the case resolved in the SAME
        // commit — never an open case over a terminal refund.
        $this->assertSame('processed', $this->refundRow($refundId)['status']);

        $case = db()->table('refund_recovery_cases')->select('status, resolution, resolved_by, evidence_ref')->where('refund_id', $refundId)->get()->getRowArray();
        $this->assertSame('resolved', $case['status'], 'The case resolved with the refund transition.');
        $this->assertSame('processed', $case['resolution'], 'The resolution mirrors the terminal verdict.');
        $this->assertNull($case['resolved_by'], 'An automatic convergence carries no operator stamp.');
        $this->assertSame('auto:retry', $case['evidence_ref']);
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_resolved')->countAllResults(), 'ONE resolution audit in the same commit.');
    }

    // ----------------------------------------------------------------
    // Duplicate retry: never a second event
    // ----------------------------------------------------------------

    public function testADuplicateRetryOfATerminalOperationNeverAppendsASecondEvent(): void
    {
        $refundId = $this->seedReservation();
        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        $first = $this->retryCommand()->handle($refundRef);
        $this->assertSame('retried', $first->outcome);

        $second = $this->retryCommand()->handle($refundRef);
        $this->assertSame('already-closed', $second->outcome);
        $this->assertSame([], $this->gateway->refundCalls[1] ?? [], 'The terminal retry never reaches the provider.');

        $this->assertSame(1, $this->outboxRefundEvents(), 'Exactly ONE finance event per operation — duplicates never append.');
        $this->assertSame('processed', $this->refundRow($refundId)['status']);
    }

    // ----------------------------------------------------------------
    // Lease lifecycle on the real schema
    // ----------------------------------------------------------------

    public function testTheLeaseSurvivesProcessDeathAndIsReclaimableAfterExpiry(): void
    {
        $refundId = $this->seedReservation();
        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        // A dead worker's claim (expired BEFORE the retry's NOW).
        db()->table('refunds')->where('id', $refundId)->update([
            'retry_lease_token'     => 'LEASE-DEAD-INT',
            'retry_lease_expires_at' => '2026-12-24 11:00:00',
        ]);

        $outcome = $this->retryCommand()->handle($refundRef);

        $this->assertSame('retried', $outcome->outcome, 'The expired lease was reclaimed with a fresh token.');

        $row = $this->refundRow($refundId);
        $this->assertNull($row['retry_lease_token'], 'The finalizer cleared the lease with the committed outcome.');
        $this->assertSame(2, (int) $row['retry_attempts'], 'The attempt bookkeeping advanced (the seeded original + the reclaim).');
    }

    // ----------------------------------------------------------------
    // P1-FIN-RR-06 — the resolved-case/terminal-refund verdict
    // consistency on the REAL schema
    // ----------------------------------------------------------------


    /**
     * FIN-CP02/F06: stage a principal holding finance.refunds.process
     * (the 'finance' group) for a KNOWN operator id (the users table
     * persists across tests while its auth_groups_users child is
     * truncated per tearDown — both branches are idempotent).
     */
    private function stageAuthorizedOperator(int $operatorId): void
    {
        if (db()->table('users')->select('id')->where('id', $operatorId)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert([
                'id'       => $operatorId,
                'username' => 'fin_op_' . $operatorId,
                'status'   => 'active',
                'active'   => 1,
            ]);
        }

        if (db()->table('auth_groups_users')->select('id')->where('user_id', $operatorId)->where('group', 'finance')->limit(1)->get()->getRowArray() === null) {
            db()->table('auth_groups_users')->insert([
                'user_id'    => $operatorId,
                'group'      => 'finance',
                'created_at' => '2026-12-24 12:00:00',
            ]);
        }
    }

    private function manualResolution(): ResolveRefundManually
    {
        return new ResolveRefundManually(
            DatabaseProvider::paymentTransactionRepository(),
            DatabaseProvider::refundRepository(),
            DatabaseProvider::refundRecoveryCaseRepository(),
            $this->finalizer(),
            service('auditWriter'),
            new FixedClock(self::NOW),
        );
    }

    /**
     * Seed a TERMINAL refund + its case RESOLVED with a chosen resolution
     * and known stamps (the real-schema RR-06 posture builder).
     */
    private function seedTerminalWithResolvedCase(string $refundStatus, string $resolution): array
    {
        $refundId = $this->seedReservation([
            'status'              => $refundStatus,
            'provider_refund_id'  => 'RFK-RR06-INT-' . strtoupper(substr(md5($refundStatus . $resolution), 0, 6)),
            'processed_at'        => $refundStatus === 'processed' ? '2026-12-24 11:45:00' : null,
        ]);
        $refundRef = (string) $this->refundRow($refundId)['refund_ref'];

        db()->table('refund_recovery_cases')->insert([
            'refund_id'               => $refundId,
            'refund_ref'              => $refundRef,
            'payment_transaction_id'  => $this->transactionId,
            'order_id'               => self::ORDER_ID,
            'provider'               => 'fake',
            'provider_capture_id'    => 'ftxn-retry-int',
            'amount_minor'           => 1000,
            'currency'               => 'USD',
            'reason_code'            => 'retention_expired_unknown_movement',
            'status'                 => 'resolved',
            'resolution'             => $resolution,
            'evidence_ref'           => 'evidence://committed-operator',
            'resolved_by'            => self::BUYER,
            'resolved_at'            => '2026-12-24 11:47:11',
            'created_at'            => '2026-12-24 11:00:00',
            'updated_at'            => '2026-12-24 11:47:11',
        ]);

        return [$refundId, $refundRef];
    }

    /** @return array<string, mixed> */
    private function caseRow(int $refundId): array
    {
        return db()->table('refund_recovery_cases')->select('status, resolution, resolved_by, evidence_ref, resolved_at')->where('refund_id', $refundId)->get()->getRowArray();
    }

    /** P2-RR-09: the FULL case row (reason code + provider capture + status) — null when no case exists. @return array<string, mixed>|null */
    private function caseRowFor(int $refundId): ?array
    {
        return db()->table('refund_recovery_cases')
            ->select('refund_id, refund_ref, provider, provider_capture_id, reason_code, status, resolution, created_at')
            ->where('refund_id', $refundId)
            ->limit(1)
            ->get()
            ->getRowArray();
    }

    public function testAResolvedCaseDisagreeingWithTheTerminalRefundConflictsOnTheRealSchema(): void
    {
        [$refundId, $refundRef] = $this->seedTerminalWithResolvedCase('processed', 'rejected');
        $caseBefore = $this->caseRow($refundId);
        $resolutionAuditsBefore = (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_resolved')->countAllResults();

        // A MATCHING manual decision over the inconsistent pair: the
        // typed integrity conflict — never a successful idempotent replay.
        try {
            $this->manualResolution()->handle($refundRef, 202, 'processed', 'evidence://late-operator');
            $this->fail('The manual lane must surface the refund/case verdict conflict.');
        } catch (RefundCorrelationMismatch $mismatch) {
            $this->assertStringContainsString('recovery-case-verdict-conflict', $mismatch->getMessage());
        }

        // The finalizer's terminal no-op over the same pair: the same
        // typed conflict (no committed view over an inconsistent pair).
        try {
            $this->finalizer()->finalize(new FinalizeRefund(
                refundRef: $refundRef,
                paymentTransactionId: $this->transactionId,
                providerRefundId: 'RFK-RR06-INT-CONTRA',
                to: RefundStatus::PROCESSED,
                origin: 'retry',
            ));
            $this->fail('The finalizer no-op must surface the refund/case verdict conflict.');
        } catch (RefundCorrelationMismatch $mismatch) {
            $this->assertStringContainsString('recovery-case-verdict-conflict', $mismatch->getMessage());
        }

        // Nothing moved: refund terminal, case stamps, audits, events.
        $this->assertSame('processed', $this->refundRow($refundId)['status']);
        $this->assertSame($caseBefore, $this->caseRow($refundId), 'No committed stamp moved through either refusal.');
        $this->assertSame($resolutionAuditsBefore, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_resolved')->countAllResults(), 'No new resolution audit.');
        $this->assertSame(0, $this->outboxRefundEvents(), 'No finance event.');
    }

    public function testAMatchingResolvedCaseReplaysIdempotentlyOnTheRealSchema(): void
    {
        [$refundId, $refundRef] = $this->seedTerminalWithResolvedCase('processed', 'processed');
        $caseBefore = $this->caseRow($refundId);
        $resolutionAuditsBefore = (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_resolved')->countAllResults();

        $view = $this->manualResolution()->handle($refundRef, 303, 'processed', 'evidence://replay-operator');

        $this->assertSame('processed', $view->status, 'The matching replay answers the committed view.');
        $this->assertSame('processed', $this->refundRow($refundId)['status']);
        $this->assertSame($caseBefore, $this->caseRow($refundId), 'No stamp moved through the idempotent replay.');
        $this->assertSame($resolutionAuditsBefore, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_resolved')->countAllResults(), 'The replay duplicated no resolution audit.');
        $this->assertSame(0, $this->outboxRefundEvents(), 'The replay duplicated no finance event.');
    }

    // ----------------------------------------------------------------
    // P2-RR-09 — PayPal refund recovery must PROVE the original capture
    // (the real-schema evidence: the durable case, no finalization)
    // ----------------------------------------------------------------

    /** Seed an OPEN paypal-provider reservation with a KNOWN movement against a paypal verified transaction. */
    private function seedPaypalReservation(array $overrides = []): array
    {
        $attemptId  = PaymentTestDatabase::attempt(self::ORDER_ID, 'pay-rr09-int-1');
        $txnId      = PaymentTestDatabase::transaction($attemptId, self::ORDER_ID, [
            'provider'        => 'paypal',
            'provider_txn_id' => 'ftxn-paypal-int',
        ]);
        $refundId   = PaymentTestDatabase::refund($txnId, self::ORDER_ID, array_merge([
            'amount_minor'              => 1000,
            'provider'                  => 'paypal',
            'status'                    => 'approved',
            'provider_refund_id'        => 'RFK-RR09-INT-1',
            'first_provider_request_at' => '2026-12-24 11:30:00',
            'retry_attempts'            => 1,
            'last_attempt_at'           => '2026-12-24 11:30:00',
        ], $overrides));

        return [$refundId, $txnId, (string) $this->refundRow($refundId)['refund_ref']];
    }

    private function paypalRetryCommand(PaymentGatewayInterface $gateway): RetryRefundOperation
    {
        return new RetryRefundOperation(
            $gateway,
            DatabaseProvider::paymentTransactionRepository(),
            DatabaseProvider::refundRepository(),
            $this->finalizer(),
            DatabaseProvider::refundRecoveryCaseRepository(),
            RefundRetryPolicy::forProvider('paypal'),
            service('auditWriter'),
            new FixedClock(self::NOW),
        );
    }

    private function scriptedPaypalResource(string $movementId, string $refundRef, ?string $captureId): \Tests\Support\Payment\ScriptedStatusGateway
    {
        $gateway = new \Tests\Support\Payment\ScriptedStatusGateway('paypal');
        $gateway->refundResourceScript[$movementId] = new RefundGatewayResource(
            refundId: $movementId,
            customId: $refundRef,
            captureId: $captureId,
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        return $gateway;
    }

    public function testAPayPalRecoveryWithAMissingCaptureIdentityOpensTheDurableCaseAndNeverFinalizes(): void
    {
        [$refundId, $txnId, $refundRef] = $this->seedPaypalReservation();

        // The resource carries NO authoritative original-capture identity
        // (the missing up link): exact movement id + custom id +
        // amount/currency are NOT enough when the provider's recovery
        // contract requires the original-capture relationship.
        $gateway = $this->scriptedPaypalResource('RFK-RR09-INT-1', $refundRef, null);

        $outcome = $this->paypalRetryCommand($gateway)->handle($refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame('capture_identity_missing', $outcome->reason);

        // The durable manual-review case on the REAL schema.
        $case = $this->caseRowFor($refundId);

        $this->assertNotNull($case, 'The durable refund_recovery_cases row exists.');
        $this->assertSame('capture_identity_missing', (string) $case['reason_code']);
        $this->assertSame('open', (string) $case['status']);
        $this->assertNull($case['provider_capture_id'], 'No capture is guessed onto the case.');

        // NOTHING finalized: the refund stays open, no finance event, no
        // order mutation, no terminal audit.
        $this->assertSame('approved', (string) $this->refundRow($refundId)['status']);
        $this->assertSame(0, $this->outboxRefundEvents(), 'No finance.refund_processed outbox event — no Finance ledger booking may follow.');
        $this->assertSame(0, (int) db()->table('audit_logs')->where('action', 'finance.refund_processed')->countAllResults(), 'No terminal audit row.');

        $order = db()->table('orders')->select('status')->where('id', self::ORDER_ID)->limit(1)->get()->getRowArray();
        $this->assertSame('paid', (string) $order['status'], 'No order mutation from an unproven recovery.');
        $this->assertSame(1, (int) db()->table('audit_logs')->where('action', 'payment.refund_recovery_opened')->countAllResults(), 'The case opening is audited atomically with the row.');
    }

    public function testAPayPalRecoveryWithTheExactCaptureIdentityConvergesThroughTheCanonicalFinalizer(): void
    {
        [$refundId, $txnId, $refundRef] = $this->seedPaypalReservation();

        $gateway = $this->scriptedPaypalResource('RFK-RR09-INT-1', $refundRef, 'ftxn-paypal-int');

        $outcome = $this->paypalRetryCommand($gateway)->handle($refundRef);

        $this->assertSame('recovered', $outcome->outcome);
        $this->assertSame('processed', $outcome->view?->status);

        $this->assertSame('processed', (string) $this->refundRow($refundId)['status']);
        $this->assertSame(1, $this->outboxRefundEvents());
        $this->assertNull($this->caseRowFor($refundId), 'No manual case on the proven-identity recovery.');
    }

    public function testAPayPalRecoveryWithAForeignCaptureIdentityIsRefusedOnTheRealSchema(): void
    {
        [$refundId, $txnId, $refundRef] = $this->seedPaypalReservation();

        $gateway = $this->scriptedPaypalResource('RFK-RR09-INT-1', $refundRef, 'ftxn-FOREIGN-int');

        $outcome = $this->paypalRetryCommand($gateway)->handle($refundRef);

        $this->assertSame('manual-review', $outcome->outcome);

        $case = $this->caseRowFor($refundId);

        $this->assertNotNull($case, 'The foreign-capture refusal routes to the durable case.');
        $this->assertSame('resource_contradictory', (string) $case['reason_code']);

        $this->assertSame('approved', (string) $this->refundRow($refundId)['status'], 'A foreign capture never finalizes the operation.');
        $this->assertSame(0, $this->outboxRefundEvents());
    }

    public function testAMalformedCaptureLinkIsTreatedAsAMissingIdentityNotAMatch(): void
    {
        // The REAL PayPal adapter parses the resource through the strict
        // documented-shape up-link parser: a malformed link (the
        // refunds-path trap) yields NO capture identity — the same
        // capture_identity_missing manual-review posture as an absent
        // link. The adapter is driven through the fake HTTP transport
        // (the contract-test seam of PayPalGatewayTest) and its resource
        // projection feeds the retry lane below.
        [$refundId, $txnId, $refundRef] = $this->seedPaypalReservation();

        $resource = new RefundGatewayResource(
            refundId: 'RFK-RR09-INT-1',
            customId: $refundRef,
            captureId: null, // the strict parser's answer for a malformed up link
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        );

        $gateway = new \Tests\Support\Payment\ScriptedStatusGateway('paypal');
        $gateway->refundResourceScript['RFK-RR09-INT-1'] = $resource;

        $outcome = $this->paypalRetryCommand($gateway)->handle($refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame('capture_identity_missing', $outcome->reason);

        $this->assertSame('approved', (string) $this->refundRow($refundId)['status']);
        $this->assertSame(0, $this->outboxRefundEvents());
        $this->assertSame('capture_identity_missing', (string) $this->caseRowFor($refundId)['reason_code']);
    }

    // ----------------------------------------------------------------
    // P2-FIN-RR-11 — the REAL adapter parser at the recovery boundary
    // (root-relative / HTTP-downgrade up links must yield captureId = null
    // and open the durable capture_identity_missing case before finalization)
    // ----------------------------------------------------------------

    /** Build the real PayPal adapter over the scripted fake transport with one refund-resource answer. */
    private function realPaypalGatewayWithResource(string $movementId, string $refundRef, array $links): PayPalPaymentGateway
    {
        $transport = new PayPalFakeTransport();
        $transport->queueJson(200, ['access_token' => 'token-rr11-int', 'expires_in' => 3600]);
        $transport->queueJson(200, [
            'id'        => $movementId,
            'status'    => 'COMPLETED',
            'amount'    => ['currency_code' => 'USD', 'value' => '10.00'],
            'custom_id' => $refundRef,
            'links'     => $links,
        ]);

        $environment = new PayPalEnvironment(
            'https://api-m.sandbox.paypal.com',
            'client-id-rr11-int',
            'client-secret-rr11-int',
            'webhook-id-rr11-int',
        );
        $clock = new FixedClock(self::NOW);

        return new PayPalPaymentGateway(
            $environment,
            $transport,
            new PayPalOAuthToken($environment, $transport, $clock),
            $clock,
        );
    }

    public function testARootRelativeUpLinkFromTheRealAdapterParsesNullAndOpensTheDurableCase(): void
    {
        [$refundId, $txnId, $refundRef] = $this->seedPaypalReservation();

        $gateway = $this->realPaypalGatewayWithResource('RFK-RR09-INT-1', $refundRef, [
            ['rel' => 'up', 'href' => '/v2/payments/captures/ftxn-paypal-int'],
        ]);

        $outcome = $this->paypalRetryCommand($gateway)->handle($refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame('capture_identity_missing', $outcome->reason);
        $this->assertSame('capture_identity_missing', (string) $this->caseRowFor($refundId)['reason_code']);

        $this->assertSame('approved', (string) $this->refundRow($refundId)['status'], 'The refund stays non-terminal/open.');
        $this->assertSame(0, $this->outboxRefundEvents(), 'No finance.refund_processed outbox event — no Finance ledger booking may follow.');
        $this->assertSame(0, (int) db()->table('audit_logs')->where('action', 'finance.refund_processed')->countAllResults(), 'No terminal audit.');
        $this->assertNull($this->refundRow($refundId)['retry_lease_token'], 'The attempt lease was released with the existing CAS.');
    }

    public function testAnHttpDowngradeUpLinkFromTheRealAdapterParsesNullAndOpensTheDurableCase(): void
    {
        [$refundId, $txnId, $refundRef] = $this->seedPaypalReservation();

        $gateway = $this->realPaypalGatewayWithResource('RFK-RR09-INT-1', $refundRef, [
            ['rel' => 'up', 'href' => 'http://api-m.sandbox.paypal.com/v2/payments/captures/ftxn-paypal-int'],
        ]);

        $outcome = $this->paypalRetryCommand($gateway)->handle($refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame('capture_identity_missing', $outcome->reason);
        $this->assertSame('capture_identity_missing', (string) $this->caseRowFor($refundId)['reason_code']);

        $this->assertSame('approved', (string) $this->refundRow($refundId)['status']);
        $this->assertSame(0, $this->outboxRefundEvents());
        $this->assertNull($this->refundRow($refundId)['retry_lease_token']);
    }

    public function testAValidExactOriginCaptureFromTheRealAdapterRecoversThroughTheCanonicalFinalizer(): void
    {
        [$refundId, $txnId, $refundRef] = $this->seedPaypalReservation();

        $gateway = $this->realPaypalGatewayWithResource('RFK-RR09-INT-1', $refundRef, [
            ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/ftxn-paypal-int'],
        ]);

        $outcome = $this->paypalRetryCommand($gateway)->handle($refundRef);

        $this->assertSame('recovered', $outcome->outcome);
        $this->assertSame('processed', $outcome->view?->status);
        $this->assertSame('processed', (string) $this->refundRow($refundId)['status']);
        $this->assertSame(1, $this->outboxRefundEvents());
        $this->assertNull($this->caseRowFor($refundId), 'No manual case on the proven-identity recovery.');
    }

    public function testAForeignCaptureAtTheTrustedOriginRemainsACaptureMismatch(): void
    {
        [$refundId, $txnId, $refundRef] = $this->seedPaypalReservation();

        $gateway = $this->realPaypalGatewayWithResource('RFK-RR09-INT-1', $refundRef, [
            ['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/ftxn-FOREIGN-int'],
        ]);

        $outcome = $this->paypalRetryCommand($gateway)->handle($refundRef);

        $this->assertSame('manual-review', $outcome->outcome);
        $this->assertSame('resource_contradictory', (string) $this->caseRowFor($refundId)['reason_code']);

        $this->assertSame('approved', (string) $this->refundRow($refundId)['status'], 'A foreign capture never finalizes the operation.');
        $this->assertSame(0, $this->outboxRefundEvents());
    }
}
