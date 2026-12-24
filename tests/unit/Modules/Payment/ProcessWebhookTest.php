<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\ProcessWebhook;
use Modules\Payment\Application\Commands\SettlePaymentSucceeded;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Entities\PaymentWebhookEvent;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
use Tests\Support\Payment\InMemoryPaymentLateRecoveryRepository;
use Tests\Support\Payment\InMemoryPaymentTransactionRepository;
use Tests\Support\Payment\InMemoryPaymentWebhookEventRepository;
use Tests\Support\Payment\InMemoryRefundRepository;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\Payment\SpyOrderStatusMutation;
use Tests\Support\Payment\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Webhook processing use case (PAY-003/PAY-004/PAY-005; unit lane —
 * frozen Order seam spies + in-memory repositories + the real fake
 * gateway so HMAC verification runs).
 *
 * The command's transaction wrappers open the shared SQLite tests
 * connection; no tables are required for these paths (all writes land
 * in the in-memory repository fakes).
 *
 * @covers PAY-003 PAY-004 PAY-005 PAY-007
 */
final class ProcessWebhookTest extends TestCase
{
    private const ORDER_ID = 5;

    private const ORDER_NUMBER = 'FM-PayHookTest0000000001';

    private const TOTAL_MINOR = 4500;

    private FakeOrderSnapshotQuery $orders;

    private SpyOrderStatusMutation $orderStatus;

    private FakePaymentGateway $gateway;

    private InMemoryPaymentAttemptRepository $attempts;

    private InMemoryPaymentTransactionRepository $transactions;

    private InMemoryPaymentWebhookEventRepository $webhookEvents;

    private InMemoryRefundRepository $refunds;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private InMemoryPaymentLateRecoveryRepository $lateRecoveries;

    private int $eventSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders   = new FakeOrderSnapshotQuery();
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'pending_payment', 7, 'USD', self::TOTAL_MINOR);

        $this->orderStatus     = new SpyOrderStatusMutation();
        $this->gateway         = new FakePaymentGateway();
        $this->attempts        = new InMemoryPaymentAttemptRepository();
        $this->transactions    = new InMemoryPaymentTransactionRepository();
        $this->webhookEvents   = new InMemoryPaymentWebhookEventRepository();
        $this->refunds         = new InMemoryRefundRepository();
        $this->outbox          = new SpyOutbox();
        $this->audit           = new SpyAuditWriter();
        $this->lateRecoveries  = new InMemoryPaymentLateRecoveryRepository();
    }

    private function command(): ProcessWebhook
    {
        return new ProcessWebhook(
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
            $this->orders,
            $this->orderStatus,
            $this->attempts,
            $this->transactions,
            $this->webhookEvents,
            $this->refunds,
            new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                $this->transactions,
                $this->webhookEvents,
                $this->refunds,
                new \Tests\Support\Payment\InMemoryRefundRecoveryCaseRepository(),
                $this->orderStatus,
                $this->outbox,
                $this->audit,
                new FixedClock(),
            ),
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    /**
     * Opens the payment attempt the webhooks confirm (initiated state,
     * the InitiatePayment output shape).
     */
    private function openAttempt(): int
    {
        return $this->attempts->insert(PaymentAttempt::initiate(
            attemptRef: 'PA-' . str_pad((string) ++$this->eventSequence, 22, '0'),
            orderId: self::ORDER_ID,
            provider: 'fake',
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            redirectUrl: '/webhooks/fake/pay-sandbox?ref=fakesn-test',
            returnUrl: '/account/orders',
            cancelUrl: null,
            idempotencyKey: 'pay-hook-key-' . $this->eventSequence,
            expiresAt: '2026-12-19 12:00:00',
        ));
    }

    /**
     * Builds a SIGNED fake-provider webhook (rawBody + headers pair).
     *
     * Refund-identity keys (P1-RF-02): `refund_ref` is the custom_id
     * correlation reference (the marketplace refundRef; EMPTY/absent =
     * the webhook carries no correlation and the lane resolves it
     * through the refund-resource lookup), `capture_id` the original
     * capture reference, and `transaction_id` the refund MOVEMENT id.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array{rawBody: string, headers: array<string, string>}
     */
    private function webhook(array $overrides = []): array
    {
        $payload = [
            'event_id'       => $overrides['event_id'] ?? 'evt-' . (++$this->eventSequence),
            'transaction_id' => $overrides['transaction_id'] ?? 'ftxn-hook-' . $this->eventSequence,
            'event_kind'    => $overrides['event_kind'] ?? 'payment_succeeded',
            'order_reference' => $overrides['order_reference'] ?? self::ORDER_NUMBER,
            'amount_minor'  => $overrides['amount_minor'] ?? self::TOTAL_MINOR,
            'currency'      => $overrides['currency'] ?? 'USD',
        ];

        if (array_key_exists('refund_ref', $overrides)) {
            $payload['refund_ref'] = $overrides['refund_ref'];
        }

        if (array_key_exists('capture_id', $overrides)) {
            $payload['capture_id'] = $overrides['capture_id'];
        }

        $rawBody = (string) json_encode($payload, JSON_THROW_ON_ERROR);

        return [
            'rawBody' => $rawBody,
            'headers' => ['X-Fake-Signature' => $this->gateway->sign($rawBody)],
        ];
    }

    // ----------------------------------------------------------------
    // PAY-003: signature verification
    // ----------------------------------------------------------------

    public function testInvalidSignatureIsRejectedBeforeAnyStateChange(): void
    {
        $this->expectException(WebhookSignatureInvalid::class);

        $this->command()->handle('fake', ['X-Fake-Signature' => 'not-a-valid-hmac'], '{"event_id":"evt-x"}');
    }

    public function testMissingSignatureHeaderIsRejected(): void
    {
        $this->expectException(WebhookSignatureInvalid::class);

        $this->command()->handle('fake', [], '{"event_id":"evt-x"}');
    }

    // ----------------------------------------------------------------
    // PAY-004: idempotency per provider event id
    // ----------------------------------------------------------------

    public function testDuplicateWebhookProducesNoSecondBusinessEffect(): void
    {
        $this->openAttempt();

        $webhook = $this->webhook(['event_id' => 'evt-dup-1', 'transaction_id' => 'ftxn-dup-1']);

        $first = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);
        $second = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($first->processed);
        $this->assertFalse($first->duplicate);

        $this->assertFalse($second->processed, 'A re-delivered event is never re-processed.');
        $this->assertTrue($second->duplicate);

        $this->assertSame([self::ORDER_ID], $this->orderStatus->paidOrderIds(), 'markPaid runs exactly once (PAY-004).');
        $this->assertCount(1, $this->transactions->rows, 'Exactly one transaction row exists.');
        $this->assertCount(1, $this->webhookEvents->rows, 'Exactly one webhook record exists (UNIQUE provider_event_id).');
    }

    public function testSecondDistinctEventForTheSameTransactionDoesNotDoubleMarkPaid(): void
    {
        $this->openAttempt();

        $first = $this->webhook(['event_id' => 'evt-a', 'transaction_id' => 'ftxn-shared']);
        $second = $this->webhook(['event_id' => 'evt-b', 'transaction_id' => 'ftxn-shared']);

        $this->command()->handle('fake', $first['headers'], $first['rawBody']);
        $outcome = $this->command()->handle('fake', $second['headers'], $second['rawBody']);

        $this->assertSame([self::ORDER_ID], $this->orderStatus->paidOrderIds(), 'A second confirming event never re-marks the order paid.');
        $this->assertCount(1, $this->transactions->rows);
        $this->assertTrue($outcome->processed, 'The payment state is already consistent with the confirmation.');
    }

    // ----------------------------------------------------------------
    // PAY-003: amount/currency verification vs the order snapshot
    // ----------------------------------------------------------------

    public function testAmountMismatchLeavesAllStateUnchanged(): void
    {
        $attemptId = $this->openAttempt();

        $webhook = $this->webhook(['amount_minor' => self::TOTAL_MINOR - 1]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertFalse($outcome->duplicate);

        $this->assertSame([], $this->orderStatus->paidOrderIds(), 'No order mutation on a mismatching report.');
        $this->assertSame([], $this->orderStatus->calls);
        $this->assertCount(0, $this->transactions->rows, 'No transaction row for a mismatching report.');
        $this->assertSame('initiated', $this->attempts->find($attemptId)?->statusValue(), 'The attempt stays initiated.');

        $record = $this->webhookEvents->rows[1] ?? null;
        $this->assertNotNull($record, 'The mismatching event itself IS recorded (forensics).');
        $this->assertNotNull($record->processedAt, 'Its disposition is committed.');
    }

    public function testUnknownOrderReferenceIsRecordedWithoutStateChange(): void
    {
        $this->openAttempt();

        $webhook = $this->webhook(['order_reference' => 'FM-DoesNotExist0000001']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertSame([], $this->orderStatus->calls);
        $this->assertCount(0, $this->transactions->rows);
        $this->assertCount(1, $this->webhookEvents->rows);
    }

    public function testUnknownEventKindIsRecordedWithoutStateChange(): void
    {
        $this->openAttempt();

        $webhook = $this->webhook(['event_kind' => 'payment_settled']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertSame([], $this->orderStatus->calls);
        $this->assertCount(0, $this->transactions->rows);
        $this->assertCount(1, $this->webhookEvents->rows, 'The unknown kind is recorded, nothing else.');
    }

    // ----------------------------------------------------------------
    // payment_succeeded (PAY-003/PAY-004)
    // ----------------------------------------------------------------

    public function testPaymentSucceededVerifiesTransactionAndMarksPaidOnce(): void
    {
        $attemptId = $this->openAttempt();

        $webhook = $this->webhook(['transaction_id' => 'ftxn-ok-1']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);
        $this->assertFalse($outcome->duplicate);
        $this->assertSame(self::ORDER_NUMBER, $outcome->orderReference);

        $this->assertSame([self::ORDER_ID], $this->orderStatus->paidOrderIds());
        $this->assertSame('ftxn-ok-1', $this->orderStatus->calls[0]['args']['providerReference']);

        $transaction = $this->transactions->findForAttempt($attemptId);
        $this->assertNotNull($transaction);
        $this->assertSame(PaymentTransactionStatus::VERIFIED, $transaction->status);
        $this->assertSame('ftxn-ok-1', $transaction->providerTxnId);
        $this->assertSame('2026-12-18 12:00:00', $transaction->verifiedAt);

        $this->assertSame(PaymentAttemptStatus::SUCCEEDED, $this->attempts->find($attemptId)?->status);

        $this->assertSame(['payment.succeeded'], $this->outbox->eventNames());
        $this->assertNotEmpty($this->audit->targetIdsFor('payment.verified_paid'));
    }

    /**
     * F-01 (financial P0 wave): a payment_succeeded webhook arriving
     * while the initiation is still in its window (the attempt row is
     * the durable phase-A intent — provider_reference/redirect_url still
     * NULL because the provider call or its phase-B commit has not
     * landed) resolves against the intent row and settles — it is NOT
     * irreversibly consumed as a processed no-op.
     */
    public function testSucceededWebhookDuringTheInitiationWindowSettlesAgainstTheIntentRow(): void
    {
        $attemptId = $this->attempts->insert(PaymentAttempt::initiate(
            attemptRef: 'PA-' . str_pad((string) ++$this->eventSequence, 22, '0'),
            orderId: self::ORDER_ID,
            provider: 'fake',
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            redirectUrl: null,
            returnUrl: '/account/orders',
            cancelUrl: null,
            idempotencyKey: 'pay-hook-key-' . $this->eventSequence,
            expiresAt: '2026-12-19 12:00:00',
            providerReference: null,
        ));

        $webhook = $this->webhook(['transaction_id' => 'ftxn-mid-init-1']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed, 'The webhook settled against the durable intent row, not consumed as a no-op.');
        $this->assertFalse($outcome->duplicate);

        $this->assertSame([self::ORDER_ID], $this->orderStatus->paidOrderIds());
        $this->assertSame(PaymentAttemptStatus::SUCCEEDED, $this->attempts->find($attemptId)?->status);
        $this->assertSame('ftxn-mid-init-1', $this->transactions->findForAttempt($attemptId)?->providerTxnId);
    }

    // ----------------------------------------------------------------
    // F-02 (financial P0 wave): late captures against EXPIRED orders
    // ----------------------------------------------------------------

    public function testSucceededWebhookAfterExpiryCreatesTheRecoveryCaseNotANormalSettlement(): void
    {
        // The order expired (sweep won before the capture landed).
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'expired', 7, 'USD', self::TOTAL_MINOR);

        $attemptId = $this->openAttempt();

        $webhook = $this->webhook(['transaction_id' => 'ftxn-late-1']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed, 'The late-capture webhook IS dispositioned — with the recovery effect.');

        // NEVER a normal settlement: no markPaid, no payment.succeeded.
        $this->assertSame([], $this->orderStatus->paidOrderIds(), 'An expired order is never marked paid.');
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());

        // The captured reality IS recorded: verified transaction + succeeded
        // attempt + the DURABLE recovery case.
        $transaction = $this->transactions->findForAttempt($attemptId);

        $this->assertNotNull($transaction);
        $this->assertSame(PaymentTransactionStatus::VERIFIED, $transaction->status);
        $this->assertSame(PaymentAttemptStatus::SUCCEEDED, $this->attempts->find($attemptId)?->status);

        $recovery = $this->lateRecoveries->findForAttempt($attemptId);

        $this->assertNotNull($recovery, 'The durable late-payment recovery case exists.');
        $this->assertSame('open', $recovery->status);
        $this->assertSame('ftxn-late-1', $recovery->providerTxnId);
        $this->assertSame(self::TOTAL_MINOR, $recovery->amountMinor);

        $this->assertNotEmpty($this->audit->targetIdsFor('payment.late_capture_detected'));
    }

    public function testRepeatedLateCaptureWebhookNeverDuplicatesTheRecoveryCase(): void
    {
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'expired', 7, 'USD', self::TOTAL_MINOR);

        $this->openAttempt();

        $webhook = $this->webhook(['event_id' => 'evt-late-2', 'transaction_id' => 'ftxn-late-2']);

        $first = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);
        $second = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($first->processed);
        $this->assertTrue($second->duplicate, 'A re-delivery is the duplicate close, never a re-run.');

        $this->assertCount(1, $this->lateRecoveries->rows, 'Exactly ONE recovery case for the provider movement.');
    }

    public function testMidSettlementExpiryRaceRoutesTheCaptureToRecovery(): void
    {
        // The sweep's expiry commit lands EXACTLY between the settlement's
        // eligibility read and markPaid's conditional update: markPaid loses
        // the window, the re-read shows 'expired' -> recovery, not a normal
        // commit with a skipped order transition.
        $attemptId = $this->openAttempt();

        $this->orderStatus->failingMethods['markPaid'] = true;
        $this->orderStatus->onMarkPaidHook = function (): void {
            $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'expired', 7, 'USD', self::TOTAL_MINOR);
        };

        $webhook = $this->webhook(['transaction_id' => 'ftxn-race-1']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);

        // The markPaid ATTEMPT is recorded by the spy and its
        // InvalidTransitionException means the transition was REFUSED —
        // the spy records the attempted call, the order state itself is
        // carried by the snapshot fake (expired).
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());
        $this->assertSame('expired', $this->orders->orderWithItems(self::ORDER_ID)?->order['status'], 'The expiry race winner keeps the order expired.');

        $recovery = $this->lateRecoveries->findForAttempt($attemptId);

        $this->assertNotNull($recovery, 'The mid-settlement expiry race lands in the durable recovery case.');
        $this->assertSame('ftxn-race-1', $recovery->providerTxnId);
    }

    public function testLateCaptureOnASweepExpiredAttemptRecordsRecoveryWithoutRelabellingTheAttempt(): void
    {
        // The sweep ALSO closed the attempt (ExpireAttempts) before the late
        // webhook arrives: the attempt keeps its terminal 'expired' state —
        // the anomaly rides the recovery case, the attempt is never
        // re-labelled.
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'expired', 7, 'USD', self::TOTAL_MINOR);

        $attemptId = $this->openAttempt();
        $this->attempts->updateStatus($attemptId, PaymentAttemptStatus::EXPIRED);

        $webhook = $this->webhook(['transaction_id' => 'ftxn-terminal-1']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);

        $this->assertSame(PaymentAttemptStatus::EXPIRED, $this->attempts->find($attemptId)?->status, 'The sweep-expired attempt KEEPS its terminal state.');
        $this->assertNotNull($this->transactions->findForAttempt($attemptId), 'The captured reality is still recorded (verified transaction row).');

        $recovery = $this->lateRecoveries->findForAttempt($attemptId);

        $this->assertNotNull($recovery, 'The recovery case carries the anomaly.');
        $this->assertSame('open', $recovery->status);
        $this->assertSame([], $this->orderStatus->paidOrderIds());
    }

    // ----------------------------------------------------------------
    // payment_failed
    // ----------------------------------------------------------------

    public function testPaymentFailedMarksTheOrderFailedAndTheAttemptFailed(): void
    {
        $attemptId = $this->openAttempt();

        $webhook = $this->webhook(['event_kind' => 'payment_failed', 'transaction_id' => 'ftxn-bad-1']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);

        $this->assertSame([self::ORDER_ID], $this->orderStatus->failedOrderIds());
        $this->assertSame(PaymentAttemptStatus::FAILED, $this->attempts->find($attemptId)?->status);

        $transaction = $this->transactions->findForAttempt($attemptId);
        $this->assertNotNull($transaction);
        $this->assertSame(PaymentTransactionStatus::FAILED, $transaction->status);

        $this->assertSame(['payment.failed'], $this->outbox->eventNames());
    }

    // ----------------------------------------------------------------
    // refund_processed (PAY-007)
    // ----------------------------------------------------------------

    /**
     * The verified payment transaction of the order (refund lane basis).
     */
    private function verifiedTransactionFor(int $attemptId): int
    {
        return $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-paid-1',
            providerEventId: 'evt-paid-1',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));
    }

    /**
     * P1-RF-02: an open manual refund reservation (requested, no
     * provider movement recorded yet) with a KNOWN operation reference.
     */
    private function seedOpenRefund(int $transactionId, int $amountMinor, string $refundRef): int
    {
        return $this->refunds->insert(\Modules\Payment\Domain\Entities\Refund::request(
            refundRef: $refundRef,
            paymentTransactionId: $transactionId,
            orderId: self::ORDER_ID,
            amountMinor: $amountMinor,
            currency: 'USD',
            provider: 'fake',
            reason: 'manual refund in flight',
            actorId: 9,
        ));
    }

    // ----------------------------------------------------------------
    // P1-RF-02 (financial P1 follow-up, Batch B): refund operation
    // identity — exact correlation replaces amount selection.
    // ----------------------------------------------------------------

    /**
     * THE defect repro: two OPEN same-amount refunds for one capture —
     * a webhook identifying operation A converges ONLY onto A; B is
     * untouched. Amount is never the selector.
     */
    public function testTwoOpenSameAmountRefundsAndAWebhookForAConvergeOnlyOntoA(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $a = 'RF-0000000000000000000idA';
        $b = 'RF-0000000000000000000idB';

        $refundA = $this->seedOpenRefund($txnId, 1000, $a);
        $refundB = $this->seedOpenRefund($txnId, 1000, $b);

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-1',
            'refund_ref'     => $a,
            'capture_id'     => 'ftxn-paid-1',
            'amount_minor'   => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);

        $aRow = $this->refunds->find($refundA);
        $bRow = $this->refunds->find($refundB);

        $this->assertSame(RefundStatus::PROCESSED, $aRow->status, 'The webhook closed operation A.');
        $this->assertSame('M-IDEN-1', $aRow->providerRefundId, 'The movement id lands on operation A.');

        $this->assertSame(RefundStatus::REQUESTED, $bRow->status, 'Operation B is NEVER converged onto by an amount match.');
        $this->assertNull($bRow->providerRefundId);

        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames(), 'ONE refund event — operation A only.');
        $this->assertSame([self::ORDER_ID], $this->orderStatus->partiallyRefundedOrderIds());
    }

    /** Unknown correlation reference: held for reconciliation, never guessed. */
    public function testARefundWebhookWithAnUnknownRefundReferenceIsHeldForReconciliation(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-2',
            'refund_ref'     => 'RF-0000000000000000000UNK',
            'capture_id'     => 'ftxn-paid-1',
            'amount_minor'   => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed, 'The unmatched webhook is recorded only — no state change.');
        $this->assertSame([], $this->refunds->rows, 'No refund row is EVER booked without exact correlation.');
        $this->assertContains('payment.refund_unmatched', $this->audit->actions(), 'The unmatched-provider-refund case is VISIBLE in the audit trail.');
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertSame([], $this->orderStatus->partiallyRefundedOrderIds());
    }

    /** Missing custom_id: the refund-resource lookup recovers the reference — never amount matching. */
    public function testARefundWebhookWithoutACustomIdResolvesItThroughTheRefundResourceLookup(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $a = 'RF-0000000000000000000lkA';
        $this->seedOpenRefund($txnId, 1000, $a);

        $this->gateway->scriptRefundResource('M-IDEN-3', new \Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource(
            refundId: 'M-IDEN-3',
            customId: $a,
            captureId: 'ftxn-paid-1',
            amountMinor: 1000,
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        ));

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-3',
            'amount_minor'   => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed, 'The lookup-resolved reference converges onto the exact operation.');
        $this->assertCount(1, $this->refunds->rows);
        $this->assertSame('M-IDEN-3', $this->refunds->find(1)->providerRefundId);
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
    }

    /**
     * P1-RF-02 follow-up (WP-6): a resource lookup that CONTRADICTS the
     * verified webhook event (amount/currency/capture/identity) is
     * unmatched — the correlation fields are never accepted because the
     * local amount happens to agree.
     */
    public function testAContradictoryRefundResourceIsUnmatchedNeverAccepted(): void
    {
        $this->gateway->scriptRefundResource('M-IDEN-CONTRA', new \Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource(
            refundId: 'M-IDEN-CONTRA',
            customId: 'RF-0000000000000000000CTR',
            captureId: 'ftxn-paid-1',
            amountMinor: 9999, // CONTRADICTS the event's 1000
            currency: 'USD',
            status: 'processed',
            rawStatus: 'COMPLETED',
        ));

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-CONTRA',
            'amount_minor'  => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed, 'A contradictory resource never converges.');
        $this->assertSame([], $this->refunds->rows, 'No refund row is booked from a contradictory resource.');
        $this->assertContains('payment.refund_unmatched', $this->audit->actions());
        $this->assertSame([], $this->outbox->eventNames());
    }

    /** A transient refund-resource lookup failure redelivers — never dispositioned as unmatched. */
    public function testAResourceLookupFailureOnTheRefundLaneRedeliversInsteadOfHolding(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $this->gateway->failNextRefundResource = true;

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-4',
            'amount_minor'   => 1000,
        ]);

        try {
            $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);
            $this->fail('The transient lookup failure must surface for provider redelivery.');
        } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable) {
        }

        $this->assertSame([], $this->refunds->rows);
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertSame(1, count($this->webhookEvents->rows), 'The intake row exists and stays undispositioned for the redelivery.');
        $this->assertNull($this->webhookEvents->rows[1]->processedAt);
    }

    /** Contradictory capture reference: held for reconciliation. */
    public function testARefundWebhookWithAContradictoryCaptureIsHeldForReconciliation(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $a = 'RF-000000000000000000capA';
        $this->seedOpenRefund($txnId, 1000, $a);

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-5',
            'refund_ref'     => $a,
            'capture_id'     => 'ftxn-A-DIFFERENT-CAPTURE',
            'amount_minor'   => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertSame(RefundStatus::REQUESTED, $this->refunds->find(1)->status, 'The reservation is untouched by contradictory metadata.');
        $this->assertContains('payment.refund_unmatched', $this->audit->actions());
        $this->assertSame([], $this->outbox->eventNames());
    }

    /** An operation already closed by ANOTHER movement is contradictory, not re-converged. */
    public function testARefundWebhookForAnOperationClosedByAnotherMovementIsHeld(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $a = 'RF-0000000000000000000mvA';
        $this->seedOpenRefund($txnId, 1000, $a);

        $first = $this->webhook([
            'event_id'        => 'evt-mv-first',
            'event_kind'      => 'refund_processed',
            'transaction_id'  => 'M-IDEN-6A',
            'refund_ref'      => $a,
            'capture_id'      => 'ftxn-paid-1',
            'amount_minor'    => 1000,
        ]);
        $this->assertTrue($this->command()->handle('fake', $first['headers'], $first['rawBody'])->processed);

        $second = $this->webhook([
            'event_id'        => 'evt-mv-second',
            'event_kind'      => 'refund_processed',
            'transaction_id'  => 'M-IDEN-6B',
            'refund_ref'      => $a,
            'capture_id'      => 'ftxn-paid-1',
            'amount_minor'    => 1000,
        ]);
        $outcome = $this->command()->handle('fake', $second['headers'], $second['rawBody']);

        $this->assertFalse($outcome->processed, 'A second movement claiming the closed operation is contradictory.');
        $this->assertSame('M-IDEN-6A', $this->refunds->find(1)->providerRefundId, 'The recorded movement stands.');
        $this->assertSame(RefundStatus::PROCESSED, $this->refunds->find(1)->status);
        $this->assertContains('payment.refund_unmatched', $this->audit->actions());
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames(), 'Still ONE refund event.');
    }

    /** A webhook amount that contradicts the reservation is metadata mismatch, not convergence. */
    public function testARefundWebhookWhoseAmountContradictsTheReservationIsHeld(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $a = 'RF-000000000000000000amtA';
        $this->seedOpenRefund($txnId, 1000, $a);

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-7',
            'refund_ref'     => $a,
            'capture_id'     => 'ftxn-paid-1',
            'amount_minor'   => 999,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertSame(1000, $this->refunds->find(1)->amountMinor, 'The reservation amount stands.');
        $this->assertSame(RefundStatus::REQUESTED, $this->refunds->find(1)->status);
        $this->assertContains('payment.refund_unmatched', $this->audit->actions());
    }

    /** No correlation AND no resource answer: nothing is booked — reconciliation owns it. */
    public function testARefundWebhookNeverBooksANewRowWithoutExactCorrelation(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        // The lookup knows the movement exists but carries no custom_id.
        $this->gateway->scriptRefundResource('M-IDEN-8', null);

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-8',
            'amount_minor'   => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertSame([], $this->refunds->rows, 'The webhook lane books NO row on its own.');
        $this->assertContains('payment.refund_unmatched', $this->audit->actions());
    }

    /** Webhook BEFORE the provider response persists: exact correlation still converges. */
    public function testAWebhookArrivingBeforeTheProviderResponseIsPersistedConvergesToTheReservation(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        // The manual refund draws against the paid order (ProcessRefund's
        // refundable-state gate).
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'paid', 7, 'USD', self::TOTAL_MINOR);

        $manualGateway = new class (self::ORDER_NUMBER) implements \Modules\Payment\Domain\Contracts\PaymentGatewayInterface {
            public ?ProcessWebhook $webhookCommand = null;

            /** @var list<\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest> */
            public array $refundRequests = [];

            public function __construct(private readonly string $orderNumberForEarlyWebhook)
            {
            }

            public function provider(): string
            {
                return 'fake';
            }

            public function refund(\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest $request): \Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult
            {
                $this->refundRequests[] = $request;

                // The provider's webhook lands WHILE the manual call is in
                // flight — carrying THIS operation's refundRef and the
                // order's number as the fake provider's own payload.
                $payload = (string) json_encode([
                    'event_id'       => 'evt-early-webhook',
                    'transaction_id' => 'M-EARLY-1',
                    'event_kind'     => 'refund_processed',
                    'order_reference' => $this->orderNumberForEarlyWebhook,
                    'amount_minor'   => $request->amountMinor,
                    'currency'       => $request->currency,
                    'refund_ref'     => $request->refundRef,
                    'capture_id'     => 'ftxn-paid-1',
                ], JSON_THROW_ON_ERROR);

                $this->webhookCommand?->handle('fake', ['X-Fake-Signature' => $this->sign($payload)], $payload);

                return new \Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult(
                    refundId: 'RFK-EARLY-OTHER',
                    status: 'processed',
                    rawStatus: 'processed',
                );
            }

            public function refundResource(string $providerRefundId): ?\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource
            {
                throw new \LogicException('not used in this lane');
            }

            public function createPayment(\Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest $request): \Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayResult
            {
                throw new \LogicException('not used in this lane');
            }

            public function capture(string $providerReference, string $idempotencyKey): \Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus
            {
                throw new \LogicException('not used in this lane');
            }

            public function verifyWebhook(\Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook $webhook): \Modules\Payment\Domain\Contracts\Gateway\VerifiedPaymentEvent
            {
                throw new \LogicException('not used in this lane');
            }

            public function statusFor(string $providerReference): ?\Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus
            {
                throw new \LogicException('not used in this lane');
            }

            /** The fake provider's signing secret (dev default — same contract as FakePaymentGateway). */
            private function sign(string $rawBody): string
            {
                $secret = (string) env('payment.fakeWebhookSecret', '');

                return hash_hmac('sha256', $rawBody, $secret !== '' ? $secret : 'dev-secret');
            }
        };

        $manualGateway->webhookCommand = $this->command();

        $processRefund = new \Modules\Payment\Application\Commands\ProcessRefund(
            $this->orders,
            $manualGateway,
            $this->transactions,
            $this->refunds,
            new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                $this->transactions,
                $this->webhookEvents,
                $this->refunds,
                new \Tests\Support\Payment\InMemoryRefundRecoveryCaseRepository(),
                $this->orderStatus,
                $this->outbox,
                $this->audit,
                new FixedClock(),
            ),
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );

        $view = $processRefund->handle(9, self::ORDER_ID, 1000, 'race');

        $this->assertSame('processed', $view->status, 'The manual settle no-ops onto the webhook-closed row.');

        $this->assertCount(1, $this->refunds->rows, 'ONE refund row — the reservation the webhook closed.');
        $row = reset($this->refunds->rows);
        $this->assertSame(RefundStatus::PROCESSED, $row->status);
        $this->assertSame('M-EARLY-1', $row->providerRefundId, 'The webhook movement is the recorded one.');
        $this->assertSame($view->refundRef, $row->refundRef, 'The settled row IS the reservation the manual command created.');
        $this->assertSame('refund-' . $view->refundRef, $manualGateway->refundRequests[0]->providerRequestId, 'The manual call carried the operation-specific idempotency key.');
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames(), 'ONE refund event through the whole race.');
        $this->assertSame([self::ORDER_ID], $this->orderStatus->partiallyRefundedOrderIds(), 'The order moved exactly once.');
    }

    /** Full-amount convergence closes the order refund flow. */
    public function testAFullRefundWebhookConvergenceMarksTheOrderFullyRefunded(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $a = 'RF-000000000000000000fulA';
        $this->seedOpenRefund($txnId, self::TOTAL_MINOR, $a);

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-9',
            'refund_ref'     => $a,
            'capture_id'     => 'ftxn-paid-1',
            'amount_minor'   => self::TOTAL_MINOR,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);
        $this->assertSame([self::ORDER_ID], $this->orderStatus->fullyRefundedOrderIds());
        $this->assertSame([], $this->orderStatus->partiallyRefundedOrderIds());
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
    }

    /** Partial-amount convergence keeps the order refund flow open. */
    public function testAPartialRefundWebhookConvergenceMarksTheOrderPartiallyRefunded(): void
    {
        $attemptId = $this->openAttempt();
        $txnId = $this->verifiedTransactionFor($attemptId);

        $a = 'RF-000000000000000000parA';
        $this->seedOpenRefund($txnId, 1000, $a);

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'M-IDEN-10',
            'refund_ref'     => $a,
            'capture_id'     => 'ftxn-paid-1',
            'amount_minor'   => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);
        $this->assertSame([self::ORDER_ID], $this->orderStatus->partiallyRefundedOrderIds());
        $this->assertSame([], $this->orderStatus->fullyRefundedOrderIds());
    }

    // ----------------------------------------------------------------
    // Serialization locks (PAY-003 / PAY-006, wave 3)
    // ----------------------------------------------------------------

    public function testAFailedWebhookRechecksTheCanonicalAttemptStateAfterTheLock(): void
    {
        $attemptId = $this->openAttempt();

        // PAY-003: a parallel failure delivery commits BETWEEN this
        // request's pre-checks and its attempt-row lock — the hook fires
        // at the lock boundary (the parallel writer's commit landing),
        // and the canonical re-read after the lock sees the attempt
        // already FAILED, closing as processed WITHOUT a second write.
        $repository = $this->attempts;
        $repository->onLockHook = static function () use ($repository, $attemptId): void {
            $repository->updateStatus($attemptId, PaymentAttemptStatus::FAILED);
        };

        $webhook = $this->webhook(['event_kind' => 'payment_failed', 'transaction_id' => 'ftxn-bad-lock-1']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed, 'The raced delivery closes processed — the effect is in place.');
        $this->assertSame(PaymentAttemptStatus::FAILED, $this->attempts->find($attemptId)?->status);

        // ZERO second-side writes: no failed transaction row was inserted
        // by this request, no payment.failed event re-emitted.
        $this->assertNull($this->transactions->findForAttempt($attemptId));
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertSame([], $this->orderStatus->failedOrderIds());
    }

    public function testTheFailedPathLocksTheWebhookRowAndRechecksProcessedAt(): void
    {
        $this->openAttempt();

        // PAY-006: the parallel delivery's processed_at stamp lands
        // exactly while this request waits on the webhook-row lock — the
        // post-lock re-check closes the request as a duplicate with ZERO
        // effects re-run.
        $webhookEvents = $this->webhookEvents;
        $this->webhookEvents->onLockHook = static function (int $id) use ($webhookEvents): void {
            $webhookEvents->markProcessed($id, '2026-12-18 12:00:01');
        };

        $webhook = $this->webhook(['event_kind' => 'payment_failed', 'transaction_id' => 'ftxn-bad-lock-2']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertTrue($outcome->duplicate);
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertSame([], $this->orderStatus->failedOrderIds());
    }

    public function testTheRefundLaneLocksTheWebhookRowAndRechecksProcessedAt(): void
    {
        $attemptId = $this->openAttempt();

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-paid-lock-r',
            providerEventId: 'evt-paid-lock-r',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));

        // P1-RF-02: the correlated open operation the webhook targets.
        $this->seedOpenRefund(1, 1000, 'RF-000000000000000000lckA');

        // PAY-006: the duplicate-refund-webhook race — the parallel
        // delivery's processed_at stamp lands while this request holds
        // the lock boundary; the post-lock re-check closes duplicate with
        // NO refund row write, NO order mutation, NO event.
        $webhookEvents = $this->webhookEvents;
        $this->webhookEvents->onLockHook = static function (int $id) use ($webhookEvents): void {
            $webhookEvents->markProcessed($id, '2026-12-18 12:00:01');
        };

        $webhook = $this->webhook([
            'event_kind'     => 'refund_processed',
            'transaction_id' => 'ftxn-refund-lock-r',
            'refund_ref'     => 'RF-000000000000000000lckA',
            'capture_id'     => 'ftxn-paid-lock-r',
            'amount_minor'   => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertTrue($outcome->duplicate);
        $this->assertCount(1, $this->refunds->rows, 'The raced refund webhook mutates NO refund row.');
        $this->assertSame(RefundStatus::REQUESTED, $this->refunds->find(1)->status);
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertSame([], $this->orderStatus->partiallyRefundedOrderIds());
    }

    public function testTheIntakeCatchPathRechecksProcessedAtBeforeDispatching(): void
    {
        $attemptId = $this->openAttempt();

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-paid-catch',
            providerEventId: 'evt-paid-catch',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));

        // PAY-006 (the audit's exact sentence): the SECOND delivery's
        // insert fails on the UNIQUE provider_event_id anchor (the
        // parallel delivery committed first) and the re-read canonical
        // row is ALREADY dispositioned — the request returns duplicate
        // and NEVER runs the dispatch.
        // 1) stage the parallel delivery's dispositioned row
        $this->webhookEvents->insert(PaymentWebhookEvent::received(
            'fake',
            'evt-catch-1',
            'refund_processed',
            '{}',
            true,
            '2026-12-18 12:00:00',
        ));
        $this->webhookEvents->markProcessed(1, '2026-12-18 12:00:01');

        // 2) this delivery: early read misses (the parallel delivery had
        // not committed yet), the insert hits the unique, the canonical
        // re-read carries the stamp.
        $this->webhookEvents->missNextFindByProviderEventId = true;
        $this->webhookEvents->failNextInsert = true;

        $webhook = $this->webhook([
            'event_id'      => 'evt-catch-1',
            'event_kind'   => 'refund_processed',
            'transaction_id' => 'ftxn-refund-catch',
            'amount_minor' => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertTrue($outcome->duplicate, 'The catch path re-checks processed_at — duplicate, never dispatched.');
        $this->assertSame([], $this->refunds->rows, 'The dispatch never ran — no refund row.');
        $this->assertSame([], $this->outbox->eventNames());
    }

    public function testTheRefundMovementReplayResolvesToTheRecordedRow(): void
    {
        $attemptId = $this->openAttempt();

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-paid-replay',
            providerEventId: 'evt-paid-replay',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));

        // First delivery converges onto the seeded operation and records
        // the refund movement.
        $this->seedOpenRefund(1, 1000, 'RF-000000000000000000rplA');

        $first = $this->webhook([
            'event_id'      => 'evt-replay-1',
            'event_kind'   => 'refund_processed',
            'transaction_id' => 'ftxn-refund-replay',
            'refund_ref'    => 'RF-000000000000000000rplA',
            'capture_id'    => 'ftxn-paid-replay',
            'amount_minor' => 1000,
        ]);

        $this->command()->handle('fake', $first['headers'], $first['rawBody']);
        $this->assertCount(1, $this->refunds->rows);

        // Second delivery: a DIFFERENT provider event id reporting the
        // SAME provider refund movement (the composite-unique race) —
        // resolves to the recorded row, no second movement.
        $second = $this->webhook([
            'event_id'      => 'evt-replay-2',
            'event_kind'   => 'refund_processed',
            'transaction_id' => 'ftxn-refund-replay',
            'refund_ref'    => 'RF-000000000000000000rplA',
            'capture_id'    => 'ftxn-paid-replay',
            'amount_minor' => 1000,
        ]);

        // A THIRD delivery re-sends the SAME event id: the duplicate
        // idempotency arm (PAY-004) — no re-dispatch at all.
        $third = $this->webhook([
            'event_id'      => 'evt-replay-1',
            'event_kind'   => 'refund_processed',
            'transaction_id' => 'ftxn-refund-replay',
            'refund_ref'    => 'RF-000000000000000000rplA',
            'capture_id'    => 'ftxn-paid-replay',
            'amount_minor' => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $second['headers'], $second['rawBody']);
        $duplicate = $this->command()->handle('fake', $third['headers'], $third['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertTrue($duplicate->duplicate, 'The re-delivered event id never re-runs the dispatch.');
        $this->assertCount(1, $this->refunds->rows, 'No second refund movement for one provider refund id.');
        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
    }
}
