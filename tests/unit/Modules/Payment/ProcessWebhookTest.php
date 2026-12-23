<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\ProcessWebhook;
use Modules\Payment\Application\Commands\SettlePaymentSucceeded;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\WebhookSignatureInvalid;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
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
     * @param array<string, mixed> $overrides
     *
     * @return array{rawBody: string, headers: array<string, string>}
     */
    private function webhook(array $overrides = []): array
    {
        $rawBody = (string) json_encode([
            'event_id'       => $overrides['event_id'] ?? 'evt-' . (++$this->eventSequence),
            'transaction_id' => $overrides['transaction_id'] ?? 'ftxn-hook-' . $this->eventSequence,
            'event_kind'    => $overrides['event_kind'] ?? 'payment_succeeded',
            'order_reference' => $overrides['order_reference'] ?? self::ORDER_NUMBER,
            'amount_minor'  => $overrides['amount_minor'] ?? self::TOTAL_MINOR,
            'currency'      => $overrides['currency'] ?? 'USD',
        ], JSON_THROW_ON_ERROR);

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

    public function testRefundProcessedWebhookBooksASeparateRefundMovement(): void
    {
        $attemptId = $this->openAttempt();

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-paid-1',
            providerEventId: 'evt-paid-1',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));

        $webhook = $this->webhook(['event_kind' => 'refund_processed', 'transaction_id' => 'ftxn-refund-1']);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);

        $this->assertSame([self::ORDER_ID], $this->orderStatus->fullyRefundedOrderIds(), 'Full amount -> markRefundFull.');
        $this->assertCount(1, $this->refunds->rows, 'Exactly one separate refund movement.');

        $refund = reset($this->refunds->rows);
        $this->assertSame(RefundStatus::PROCESSED, $refund->status);
        $this->assertSame(self::TOTAL_MINOR, $refund->amountMinor);
        $this->assertSame('ftxn-refund-1', $refund->providerRefundId);

        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
        $this->assertNotEmpty($this->audit->targetIdsFor('finance.refund_processed'));
    }

    public function testPartialRefundWebhookMarksTheOrderPartiallyRefunded(): void
    {
        $attemptId = $this->openAttempt();

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-paid-2',
            providerEventId: 'evt-paid-2',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));

        $webhook = $this->webhook([
            'event_kind'   => 'refund_processed',
            'transaction_id' => 'ftxn-refund-2',
            'amount_minor' => 1000,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertTrue($outcome->processed);
        $this->assertSame([self::ORDER_ID], $this->orderStatus->partiallyRefundedOrderIds());
        $this->assertSame([], $this->orderStatus->fullyRefundedOrderIds());
    }

    // ----------------------------------------------------------------
    // Cumulative refund bound on the webhook lane (PAY-002, wave 3)
    // ----------------------------------------------------------------

    public function testAnOverRefundWebhookPastTheCumulativeBoundIsRecordedOnly(): void
    {
        $attemptId = $this->openAttempt();

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-paid-or',
            providerEventId: 'evt-paid-or',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));

        // A prior refund of 3500 already reserves the money: the
        // remaining unrefunded slice is 1000.
        $this->refunds->insert(\Modules\Payment\Domain\Entities\Refund::request(
            refundRef: 'RF-000000000000000000orb1',
            paymentTransactionId: 1,
            orderId: self::ORDER_ID,
            amountMinor: 3500,
            currency: 'USD',
            provider: 'fake',
            reason: 'prior refund',
            actorId: null,
        ));

        $webhook = $this->webhook([
            'event_kind'   => 'refund_processed',
            'transaction_id' => 'ftxn-refund-or',
            'amount_minor' => 1001,
        ]);

        $outcome = $this->command()->handle('fake', $webhook['headers'], $webhook['rawBody']);

        $this->assertFalse($outcome->processed);
        $this->assertCount(1, $this->refunds->rows, 'The over-bound refund webhook books NO refund row.');
        $this->assertSame([], $this->orderStatus->partiallyRefundedOrderIds());
        $this->assertSame([], $this->orderStatus->fullyRefundedOrderIds());
    }
}
