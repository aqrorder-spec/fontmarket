<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\CapturePendingPayment;
use Modules\Payment\Application\Commands\SettlePaymentSucceeded;
use Modules\Payment\Application\DTO\SettlementStatus;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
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
 * Capture-on-return use case (PAY-005 wave 4; unit lane).
 *
 * The buyer landing back from the provider approve page is the natural
 * capture trigger: the command resolves the order's pending attempt,
 * captures through the gateway seam with a STABLE idempotency key
 * (provider-side deduplication across landing retries), cross-checks the
 * reported amount/currency against the attempt's trusted snapshot, and
 * settles ONLY successes through the SHARED serialization protocol
 * (SettlePaymentSucceeded — same lock, same idempotency anchors the
 * webhook and reconciliation lanes use).
 *
 * Failure/decline STATE TRANSITIONS deliberately stay with the webhook
 * lanes (PAYMENT.CAPTURE.DENIED is a subscribed event; the webhook
 * protocol owns the failed-lane serialization): a declined capture here
 * closes as a no-effect — never a second, divergent failure writer.
 *
 * @covers PAY-005
 */
final class CapturePendingPaymentTest extends TestCase
{
    private const ORDER_ID = 5;

    private const ORDER_NUMBER = 'FM-CaptureTest0000000001';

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

    private function command(): CapturePendingPayment
    {
        return new CapturePendingPayment(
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
            $this->orders,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function seedAttempt(array $overrides = []): int
    {
        static $sequence = 0;
        $sequence++;

        $row = [
            'id'               => $sequence,
            'attempt_ref'      => 'PA-cap' . str_pad((string) $sequence, 19, '0', STR_PAD_LEFT),
            'order_id'         => $overrides['orderId'] ?? self::ORDER_ID,
            'provider'         => $overrides['provider'] ?? 'paypal',
            'provider_reference' => array_key_exists('providerReference', $overrides) ? $overrides['providerReference'] : 'PAYID-CAP-9',
            'amount_minor'    => $overrides['amountMinor'] ?? self::TOTAL_MINOR,
            'currency'        => $overrides['currency'] ?? 'USD',
            'status'           => $overrides['status'] ?? PaymentAttemptStatus::REDIRECTED->value,
            'redirect_url'    => $overrides['redirectUrl'] ?? 'https://provider/approve?token=x',
            'return_url'      => '/account/orders',
            'cancel_url'      => '/cart',
            'idempotency_key' => $overrides['idempotencyKey'] ?? ('chk-key-' . $sequence),
            'created_at'      => '2026-12-18 08:00:00',
            'updated_at'      => '2026-12-18 08:00:00',
            'expires_at'      => '2026-12-19 08:00:00',
        ];

        $this->attempts->rows[(int) $row['id']] = \Modules\Payment\Domain\Entities\PaymentAttempt::fromRow($row);

        return (int) $row['id'];
    }

    private function scriptedCapture(string $status, int $amountMinor = self::TOTAL_MINOR, string $currency = 'USD'): PaymentGatewayStatus
    {
        return new PaymentGatewayStatus(
            providerTxnId: 'CAPTURE-SCRIPTED',
            status: $status,
            amountMinor: $amountMinor,
            currency: $currency,
        );
    }

    // ----------------------------------------------------------------
    // The capture happy path
    // ----------------------------------------------------------------

    public function testCapturesThePendingAttemptWithAStableKeyAndSettlesThroughTheSharedProtocol(): void
    {
        $attemptId = $this->seedAttempt();
        $this->gateway->captureScript['PAYID-CAP-9'] = $this->scriptedCapture('succeeded');

        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('captured', $outcome->status);
        $this->assertSame('CAPTURE-SCRIPTED', $outcome->providerTxnId);

        // The capture key is STABLE per attempt (the attempt's own
        // idempotency key) — a landing retry replays the same provider
        // capture, never a second one.
        $this->assertSame([['reference' => 'PAYID-CAP-9', 'idempotencyKey' => 'cap-chk-key-1']], $this->gateway->captureCalls);

        // Settlement went through the shared protocol: verified
        // transaction + attempt succeeded + order paid.
        $transaction = $this->transactions->findForAttempt($attemptId);
        $this->assertNotNull($transaction);
        $this->assertSame(PaymentTransactionStatus::VERIFIED, $transaction->status);

        $this->assertSame(PaymentAttemptStatus::SUCCEEDED, $this->attempts->find($attemptId)->status);
        $this->assertSame([self::ORDER_ID], $this->orderStatus->paidOrderIds());
    }

    public function testSecondLandingClosesAsAlreadySettledWithoutAnyProviderCall(): void
    {
        $attemptId = $this->seedAttempt();
        $this->gateway->captureScript['PAYID-CAP-9'] = $this->scriptedCapture('succeeded');

        $this->command()->captureForOrder(self::ORDER_ID);
        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('already_settled', $outcome->status);

        // Exactly ONE provider capture for the whole flow.
        $this->assertCount(1, $this->gateway->captureCalls);
    }

    // ----------------------------------------------------------------
    // No-effect / refusal arms
    // ----------------------------------------------------------------

    public function testOrderWithoutAnAttemptClosesNoEffectWithoutAProviderCall(): void
    {
        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('no_effect', $outcome->status);
        $this->assertSame('no-attempt', $outcome->reason);
        $this->assertSame([], $this->gateway->captureCalls);
    }

    public function testAttemptWithoutAProviderReferenceClosesUnresolved(): void
    {
        $this->seedAttempt(['providerReference' => null]);

        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('unresolved', $outcome->status);
        $this->assertSame('no-provider-reference', $outcome->reason);
        $this->assertSame([], $this->gateway->captureCalls);
    }

    public function testAlreadyVerifiedAttemptSkipsTheProviderCallEntirely(): void
    {
        $attemptId = $this->seedAttempt();

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'paypal',
            providerTxnId: 'CAPTURE-EXISTING',
            providerEventId: 'wh-1',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));

        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('already_settled', $outcome->status);
        $this->assertSame([], $this->gateway->captureCalls, 'A verified attempt never re-captures.');
    }

    public function testTerminalAttemptStatusesCloseNoEffect(): void
    {
        $this->seedAttempt(['status' => PaymentAttemptStatus::FAILED->value]);

        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('no_effect', $outcome->status);
        $this->assertStringContainsString('failed', $outcome->reason);
        $this->assertSame([], $this->gateway->captureCalls);
    }

    public function testDeclinedCaptureClosesNoEffectAndLeavesStateTransitionsToTheWebhookLanes(): void
    {
        $attemptId = $this->seedAttempt();
        $this->gateway->captureScript['PAYID-CAP-9'] = $this->scriptedCapture('failed');

        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('no_effect', $outcome->status);
        $this->assertStringContainsString('failed', $outcome->reason);

        // No settlement, no order mutation, no attempt transition — the
        // PAYMENT.CAPTURE.DENIED webhook lane owns the failed-lane protocol.
        $this->assertNull($this->transactions->findForAttempt($attemptId));
        $this->assertSame([], $this->orderStatus->paidOrderIds());
        $this->assertSame(PaymentAttemptStatus::REDIRECTED, $this->attempts->find($attemptId)->status);
    }

    public function testAmountMismatchIsNeverTrusted(): void
    {
        $attemptId = $this->seedAttempt();
        $this->gateway->captureScript['PAYID-CAP-9'] = $this->scriptedCapture('succeeded', 9999);

        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('no_effect', $outcome->status);
        $this->assertSame('amount-mismatch', $outcome->reason);
        $this->assertNull($this->transactions->findForAttempt($attemptId));
        $this->assertSame([], $this->orderStatus->paidOrderIds());
    }

    // ----------------------------------------------------------------
    // F-02 (financial P0 wave): order eligibility on the capture path
    // ----------------------------------------------------------------

    public function testExpiredOrderIsNotACaptureCandidate(): void
    {
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'expired', 7, 'USD', self::TOTAL_MINOR);

        $this->seedAttempt();

        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('no_effect', $outcome->status);
        $this->assertSame('order-expired', $outcome->reason);
        $this->assertSame([], $this->gateway->captureCalls, 'An expired order never triggers a provider capture call.');
    }

    public function testCaptureRacingTheExpirySweepLandsInTheRecoveryCase(): void
    {
        // The sweep's expiry commit lands between the capture's
        // eligibility read and markPaid: the capture SUCCEEDED provider
        // side, markPaid loses the window, the re-read shows expired ->
        // the durable recovery case, never a normal 'captured' answer.
        $attemptId = $this->seedAttempt();
        $this->gateway->captureScript['PAYID-CAP-9'] = $this->scriptedCapture('succeeded');

        $this->orderStatus->failingMethods['markPaid'] = true;
        $this->orderStatus->onMarkPaidHook = function (): void {
            $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'expired', 7, 'USD', self::TOTAL_MINOR);
        };

        $outcome = $this->command()->captureForOrder(self::ORDER_ID);

        $this->assertSame('late_recovery', $outcome->status);
        $this->assertNotContains('payment.succeeded', $this->outbox->eventNames());

        $recovery = $this->lateRecoveries->findForAttempt($attemptId);

        $this->assertNotNull($recovery, 'The mid-race capture lands in the durable recovery case.');
        $this->assertSame('CAPTURE-SCRIPTED', $recovery->providerTxnId);
        $this->assertSame('expired', $this->orders->orderWithItems(self::ORDER_ID)?->order['status']);
    }

    public function testGatewayRefusalPropagatesToTheCaller(): void
    {
        $this->seedAttempt();
        $this->gateway->captureFailure = GatewayUnavailable::forFailure('paypal', 'HTTP 422 ORDER_NOT_APPROVED');

        $this->expectException(GatewayUnavailable::class);

        $this->command()->captureForOrder(self::ORDER_ID);
    }
}
