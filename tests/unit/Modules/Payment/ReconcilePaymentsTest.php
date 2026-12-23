<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\ReconcilePayments;
use Modules\Payment\Application\Commands\SettlePaymentSucceeded;
use Modules\Payment\Application\DTO\ReconciliationResult;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus;
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
use Tests\Support\Payment\InMemoryPaymentLateRecoveryRepository;
use Tests\Support\Payment\InMemoryPaymentTransactionRepository;
use Tests\Support\Payment\ScriptedStatusGateway;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\Payment\SpyOrderStatusMutation;
use Tests\Support\Payment\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Payment reconciliation use case (PAY-006; unit lane — session-18 first
 * dedicated coverage, session-19 F-09/F-09-failure-injection extension):
 *
 *   - the stored provider_reference column drives the status inquiry; the
 *     legacy fake-redirect '?ref=' parse remains a fallback;
 *   - already-verified attempts count as alreadySettled (never re-asked);
 *   - a mismatched amount is never trusted;
 *   - F-09: a settlement failure at ANY write/effect seam (transaction
 *     insert, attempt update, order mutation, outbox, audit, transaction
 *     machinery refusing to open) is counted as failed — never as
 *     synchronized/committed — and the later effects (markPaid, outbox,
 *     audit) never fire;
 *   - the reconcile() result now carries the explicit five-counter
 *     vocabulary (scanned/committed/alreadySettled/unresolved/failed).
 *
 * The clock is fixed at 2026-12-18 12:00:00, so the reconcile window
 * (RECONCILE_WINDOW_SECONDS = 3600) scans attempts created before
 * 11:00:00; the fixture rows below are stamped 08:00:00.
 *
 * @covers PAY-006
 */
final class ReconcilePaymentsTest extends TestCase
{
    private const ORDER_ID = 5;

    private const ORDER_NUMBER = 'FM-PayTestOne00000000001';

    private const TOTAL_MINOR = 4500;

    private FakeOrderSnapshotQuery $orders;

    private InMemoryPaymentAttemptRepository $attempts;

    private InMemoryPaymentTransactionRepository $transactions;

    private ScriptedStatusGateway $gateway;

    private SpyOrderStatusMutation $orderStatus;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private InMemoryPaymentLateRecoveryRepository $lateRecoveries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders       = new FakeOrderSnapshotQuery();
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'pending_payment', 7, 'USD', self::TOTAL_MINOR);

        $this->attempts     = new InMemoryPaymentAttemptRepository();
        $this->transactions = new InMemoryPaymentTransactionRepository();
        $this->gateway     = new ScriptedStatusGateway('paypal');
        $this->orderStatus = new SpyOrderStatusMutation();
        $this->outbox      = new SpyOutbox();
        $this->audit       = new SpyAuditWriter();
        $this->lateRecoveries = new InMemoryPaymentLateRecoveryRepository();
    }

    private function command(): ReconcilePayments
    {
        return new ReconcilePayments(
            $this->gateway,
            new SettlePaymentSucceeded(
                $this->orders,
                $this->orderStatus,
                $this->attempts,
                $this->transactions,
                $this->lateRecoveries,
                $this->outbox,
                $this->audit,
                new FixedClock(),
            ),
            $this->attempts,
            $this->transactions,
            $this->audit,
            new FixedClock(),
        );
    }

    /**
     * Seed a reconcilable attempt row directly (older than the window),
     * bypassing the in-memory repository's created_at stamp.
     *
     * @param array<string, mixed> $overrides
     */
    private function seedAttempt(array $overrides = []): int
    {
        static $sequence = 0;
        $sequence++;

        // 'recon' + zero-padded sequence = exactly 22 base62 chars.
        $attemptRef = 'PA-recon' . str_pad((string) $sequence, 17, '0', STR_PAD_LEFT);

        $row = [
            'id'               => $sequence,
            'attempt_ref'      => $attemptRef,
            'order_id'         => $overrides['orderId'] ?? self::ORDER_ID,
            'provider'         => $overrides['provider'] ?? 'paypal',
            'provider_reference' => $overrides['providerReference'] ?? null,
            'amount_minor'    => $overrides['amountMinor'] ?? self::TOTAL_MINOR,
            'currency'        => $overrides['currency'] ?? 'USD',
            'status'           => $overrides['status'] ?? \Modules\Payment\Domain\Enums\PaymentAttemptStatus::REDIRECTED->value,
            'redirect_url'    => $overrides['redirectUrl'] ?? null,
            'return_url'      => '/account/orders',
            'cancel_url'      => '/cart',
            'idempotency_key' => 'recon-' . $sequence,
            'created_at'      => '2026-12-18 08:00:00',
            'updated_at'      => '2026-12-18 08:00:00',
            'expires_at'      => '2026-12-19 08:00:00',
        ];

        $this->attempts->rows[(int) $row['id']] = \Modules\Payment\Domain\Entities\PaymentAttempt::fromRow($row);

        return (int) $row['id'];
    }

    /**
     * Script the gateway's succeeded answer for a reference.
     */
    private function scriptSucceeded(string $reference, string $providerTxnId = 'CAPTURE-1'): void
    {
        $this->gateway->statusScript[$reference] = new PaymentGatewayStatus(
            providerTxnId: $providerTxnId,
            status: 'succeeded',
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
        );
    }

    /**
     * No settlement-SUCCESS audit row exists: every 'payment.reconciled'
     * record targets payment_attempt (a note), none targets
     * payment_transaction (the committed-settlement shape).
     */
    private function assertNoSettlementSuccessAudit(): void
    {
        foreach ($this->audit->records as $record) {
            $this->assertNotSame(
                'payment_transaction',
                $record['target_type'],
                'A failed settlement never leaves the committed-settlement audit shape.',
            );
        }
    }

    // ----------------------------------------------------------------
    // The stored provider_reference drives the real-provider inquiry
    // ----------------------------------------------------------------

    public function testAPayPalShapedAttemptReconcilesFromTheStoredProviderReference(): void
    {
        // A REAL-provider attempt: the PayPal approve link carries
        // '?token=', never the '?ref=' the legacy parse looks for — only
        // the stored column can answer this (the session-18 defect: this
        // row used to reconcile as 'no-provider-reference').
        $attemptId = $this->seedAttempt([
            'provider'          => 'paypal',
            'providerReference' => 'PAYPAL-ORD-123',
            'redirectUrl'       => 'https://www.sandbox.paypal.com/checkoutnow?token=PAYPAL-ORD-123',
        ]);

        $this->scriptSucceeded('PAYPAL-ORD-123', 'CAPTURE-1');

        $result = $this->command()->reconcile();

        $this->assertInstanceOf(ReconciliationResult::class, $result);
        $this->assertSame(1, $result->scanned);
        $this->assertSame(1, $result->committed, 'A confirmed-commit settlement counts as committed.');
        $this->assertSame(0, $result->alreadySettled);
        $this->assertSame(0, $result->unresolved);
        $this->assertSame(0, $result->failed);
        $this->assertSame(
            ['scanned' => 1, 'synchronized' => 1, 'already_settled' => 0, 'unresolved' => 0, 'failed' => 0],
            $result->toArray(),
        );
        $this->assertSame(['PAYPAL-ORD-123'], $this->gateway->inquiredReferences, 'The STORED reference is the inquiry key.');

        $attempt = $this->attempts->find($attemptId);
        $this->assertNotNull($attempt);
        $this->assertSame(\Modules\Payment\Domain\Enums\PaymentAttemptStatus::SUCCEEDED, $attempt->status);

        $verified = $this->transactions->findVerifiedForAttempt($attemptId);
        $this->assertNotNull($verified, 'A verified transaction row was committed.');
        $this->assertSame('CAPTURE-1', $verified->providerTxnId);
        $this->assertSame('recon-PAYPAL-ORD-123', $verified->providerEventId);

        $this->assertSame([self::ORDER_ID], $this->orderStatus->paidOrderIds(), 'The order was marked paid.');
        $this->assertContains('payment.succeeded', $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // Legacy fallback: fake-adapter rows written before the column
    // ----------------------------------------------------------------

    // ----------------------------------------------------------------
    // F-02 (financial P0 wave): expired orders never 'synchronize'
    // ----------------------------------------------------------------

    public function testExpiredOrderCaptureRoutesToRecoveryNeverNormalSettlement(): void
    {
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'expired', 7, 'USD', self::TOTAL_MINOR);

        $attemptId = $this->seedAttempt(['providerReference' => 'PAYID-EXP-1']);
        $this->scriptSucceeded('PAYID-EXP-1', 'CAPTURE-EXP-1');

        $result = $this->command()->reconcile();

        // The recovery outcome has its OWN counter — an expired order is
        // never counted as synchronized/committed.
        $this->assertSame(1, $result->scanned);
        $this->assertSame(0, $result->committed);
        $this->assertSame(1, $result->recovered);

        // Never a normal settlement.
        $this->assertSame([], $this->orderStatus->paidOrderIds());
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());

        $recovery = $this->lateRecoveries->findForAttempt($attemptId);

        $this->assertNotNull($recovery, 'The durable recovery case exists for the late capture.');
        $this->assertSame('CAPTURE-EXP-1', $recovery->providerTxnId);
    }

    public function testRecoveryOutcomeIsIdempotentAcrossReconciliationRuns(): void
    {
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'expired', 7, 'USD', self::TOTAL_MINOR);

        $attemptId = $this->seedAttempt(['providerReference' => 'PAYID-EXP-2']);
        $this->scriptSucceeded('PAYID-EXP-2', 'CAPTURE-EXP-2');

        $first  = $this->command()->reconcile();
        $second = $this->command()->reconcile();

        $this->assertSame(1, $first->recovered);

        // The second run: the verified transaction's cheap pre-check skips
        // the attempt entirely — still exactly ONE recovery case.
        $this->assertSame(0, $second->recovered);
        $this->assertSame(1, $second->alreadySettled, 'The already-verified attempt is skipped idempotently.');
        $this->assertCount(1, $this->lateRecoveries->rows);
        $this->assertSame([], $this->orderStatus->paidOrderIds());
    }

    public function testLegacyAttemptWithoutStoredReferenceStillParsesTheFakeRedirect(): void
    {
        $this->seedAttempt([
            'provider'          => 'fake',
            'providerReference' => null,
            'redirectUrl'       => '/webhooks/fake/pay-sandbox?ref=fakesn-legacy-row',
        ]);

        $this->scriptSucceeded('fakesn-legacy-row', 'CAPTURE-LEGACY');

        $result = $this->command()->reconcile();

        $this->assertSame(1, $result->committed);
        $this->assertSame(0, $result->failed);
        $this->assertSame(['fakesn-legacy-row'], $this->gateway->inquiredReferences);
        $this->assertSame([self::ORDER_ID], $this->orderStatus->paidOrderIds());
    }

    // ----------------------------------------------------------------
    // Idempotency: already-verified attempts are never re-asked
    // ----------------------------------------------------------------

    public function testAlreadyVerifiedAttemptsAreSkippedIdempotently(): void
    {
        $attemptId = $this->seedAttempt([
            'providerReference' => 'PAYPAL-ORD-VERIFIED',
        ]);

        $this->transactions->insert(\Modules\Payment\Domain\Entities\PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'CAPTURE-EARLIER',
            providerEventId: 'WH-EARLIER-1',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 09:00:00',
        ));

        $result = $this->command()->reconcile();

        $this->assertSame(1, $result->scanned);
        $this->assertSame(0, $result->committed);
        $this->assertSame(1, $result->alreadySettled, 'An already-verified attempt is counted as already-settled (its own category), never re-asked.');
        $this->assertSame(0, $result->unresolved);
        $this->assertSame(0, $result->failed);
        $this->assertSame([], $this->gateway->inquiredReferences, 'A verified attempt never triggers a provider inquiry.');
        $this->assertSame([], $this->orderStatus->paidOrderIds(), 'No second markPaid.');
    }

    // ----------------------------------------------------------------
    // Amount/currency cross-check before trusting the provider report
    // ----------------------------------------------------------------

    public function testAmountMismatchIsSkippedWithoutAnyStateChange(): void
    {
        $this->seedAttempt([
            'providerReference' => 'PAYPAL-ORD-MISMATCH',
        ]);

        $this->gateway->statusScript['PAYPAL-ORD-MISMATCH'] = new PaymentGatewayStatus(
            providerTxnId: 'CAPTURE-WRONG',
            status: 'succeeded',
            amountMinor: self::TOTAL_MINOR + 1,
            currency: 'USD',
        );

        $result = $this->command()->reconcile();

        $this->assertSame(0, $result->committed);
        $this->assertSame(1, $result->unresolved);
        $this->assertSame(0, $result->failed);
        $this->assertSame([], $this->orderStatus->paidOrderIds(), 'A mismatched report never marks paid.');
        $this->assertNull($this->transactions->findVerifiedForOrder(self::ORDER_ID));
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // Unknown reference / non-succeeded verdict stay unresolved
    // ----------------------------------------------------------------

    public function testProviderUnknownAndPendingReportsStayUnresolved(): void
    {
        $unknown = $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-GONE']);
        $pending = $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-PENDING']);

        $this->gateway->statusScript['PAYPAL-ORD-PENDING'] = new PaymentGatewayStatus(
            providerTxnId: 'CAPTURE-PENDING',
            status: 'pending',
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
        );

        $result = $this->command()->reconcile();

        $this->assertSame(2, $result->scanned);
        $this->assertSame(0, $result->committed);
        $this->assertSame(2, $result->unresolved);
        $this->assertSame(0, $result->failed);
        $this->assertSame([], $this->orderStatus->paidOrderIds());

        foreach ([$unknown, $pending] as $attemptId) {
            $attempt = $this->attempts->find($attemptId);
            $this->assertNotNull($attempt);
            $this->assertNotSame(\Modules\Payment\Domain\Enums\PaymentAttemptStatus::SUCCEEDED, $attempt->status);
        }

        $this->assertNull($this->transactions->findVerifiedForOrder(self::ORDER_ID));
    }

    // ----------------------------------------------------------------
    // F-09 failure injection: every effect seam reports failed, never
    // synchronized, and the later effects never fire
    // ----------------------------------------------------------------

    public function testTransactionInsertFailureIsCountedFailedWithNoSuccessEffects(): void
    {
        $attemptId = $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-INSERTFAIL']);
        $this->scriptSucceeded('PAYPAL-ORD-INSERTFAIL', 'CAPTURE-INSERTFAIL');
        $this->transactions->failOnInsert = true;

        $result = $this->command()->reconcile();

        $this->assertSame(1, $result->scanned);
        $this->assertSame(0, $result->committed, 'A rolled-back settlement is NEVER synchronized.');
        $this->assertSame(1, $result->failed, 'The failure is counted, not swallowed.');
        $this->assertSame([], $this->orderStatus->paidOrderIds(), 'No markPaid after the failed insert.');
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());
        $this->assertNoSettlementSuccessAudit();

        $attempt = $this->attempts->find($attemptId);
        $this->assertNotNull($attempt);
        $this->assertNotSame(\Modules\Payment\Domain\Enums\PaymentAttemptStatus::SUCCEEDED, $attempt->status, 'The attempt is not mutated.');
        $this->assertSame(0, db_connect()->transDepth, 'The failed settlement left no open transaction.');
    }

    public function testAttemptStatusUpdateFailureIsCountedFailedWithNoSuccessEffects(): void
    {
        $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-UPDATEFAIL']);
        $this->scriptSucceeded('PAYPAL-ORD-UPDATEFAIL', 'CAPTURE-UPDATEFAIL');
        $this->attempts->failOnUpdateStatus = true;

        $result = $this->command()->reconcile();

        $this->assertSame(0, $result->committed);
        $this->assertSame(1, $result->failed);
        $this->assertSame([], $this->orderStatus->paidOrderIds(), 'No markPaid after the failed attempt update.');
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());
        $this->assertNoSettlementSuccessAudit();
        $this->assertSame(0, db_connect()->transDepth);
    }

    public function testOrderStatusMutationHardFailureIsCountedFailed(): void
    {
        // InvalidTransitionException is the DESIGNED race-swallow; a HARD
        // failure (storage outage behind the frozen seam) must fail the
        // settlement, never report it synchronized.
        $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-ORDERFAIL']);
        $this->scriptSucceeded('PAYPAL-ORD-ORDERFAIL', 'CAPTURE-ORDERFAIL');
        $this->orderStatus->hardFailMethods = ['markPaid' => true];

        $result = $this->command()->reconcile();

                $this->assertSame(0, $result->committed);
        $this->assertSame(1, $result->failed);
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());
        $this->assertNoSettlementSuccessAudit();
        $this->assertSame(0, db_connect()->transDepth);
    }

    public function testOutboxAppendFailureIsCountedFailedWithNoSuccessAudit(): void
    {
        $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-OUTBOXFAIL']);
        $this->scriptSucceeded('PAYPAL-ORD-OUTBOXFAIL', 'CAPTURE-OUTBOXFAIL');
        $this->outbox->failOnAppend = true;

        $result = $this->command()->reconcile();

        $this->assertSame(0, $result->committed);
        $this->assertSame(1, $result->failed);
        $this->assertNoSettlementSuccessAudit();
        $this->assertSame(0, db_connect()->transDepth);
    }

    public function testAuditWriterFailureIsCountedFailedNeverCommitted(): void
    {
        $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-AUDITFAIL']);
        $this->scriptSucceeded('PAYPAL-ORD-AUDITFAIL', 'CAPTURE-AUDITFAIL');
        $this->audit->failOnRecord = true;

        $result = $this->command()->reconcile();

        $this->assertSame(0, $result->committed, 'A settlement whose audit row failed is never reported committed.');
        $this->assertSame(1, $result->failed);
        $this->assertSame(0, db_connect()->transDepth);
    }

    public function testTransactionMachineryRefusingToOpenIsCountedFailedWithZeroWrites(): void
    {
        // The CI4 connection refuses transBegin() when transactions are
        // disabled — the harness-permitted stand-in for a commit-level
        // machinery failure: the settlement must abort BEFORE any write
        // and report failed (never synchronized), with the failure note
        // auditable on the attempt side.
        $attemptId = $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-NOTXN']);
        $this->scriptSucceeded('PAYPAL-ORD-NOTXN', 'CAPTURE-NOTXN');

        $db = db_connect();
        $db->transEnabled = false;

        try {
            $result = $this->command()->reconcile();
        } finally {
            $db->transEnabled = true;
        }

        $this->assertSame(1, $result->scanned);
        $this->assertSame(0, $result->committed);
        $this->assertSame(1, $result->failed);
        $this->assertSame(['PAYPAL-ORD-NOTXN'], $this->gateway->inquiredReferences, 'The inquiry itself ran (it precedes the settlement).');
        $this->assertSame([], $this->orderStatus->paidOrderIds());
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());

        $attempt = $this->attempts->find($attemptId);
        $this->assertNotNull($attempt);
        $this->assertNotSame(\Modules\Payment\Domain\Enums\PaymentAttemptStatus::SUCCEEDED, $attempt->status);
        $this->assertSame(0, $db->transDepth);
    }

    // ----------------------------------------------------------------
    // The failed lane is AUDITED as a failure note (never a success row)
    // ----------------------------------------------------------------

    public function testFailedSettlementIsAuditedAsASynchronizationFailureNote(): void
    {
        $this->seedAttempt(['providerReference' => 'PAYPAL-ORD-NOTE']);
        $this->scriptSucceeded('PAYPAL-ORD-NOTE', 'CAPTURE-NOTE');
        $this->transactions->failOnInsert = true;

        $this->command()->reconcile();

        $rows = $this->audit->records;
        $notes = array_filter($rows, static fn (array $row): bool => ($row['action'] ?? '') === 'payment.reconciled');

        $this->assertNotEmpty($notes, 'The failed attempt is observable in the audit trail.');
        $found = false;

        foreach ($notes as $note) {
            if (($note['context']['outcome'] ?? '') === 'synchronization-failed') {
                $found = true;
            }
        }

        $this->assertTrue($found, 'The failure carries the synchronization-failed outcome, not a success context.');
    }
}
