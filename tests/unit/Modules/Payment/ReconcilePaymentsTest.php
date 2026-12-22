<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\ReconcilePayments;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus;
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
use Tests\Support\Payment\InMemoryPaymentTransactionRepository;
use Tests\Support\Payment\ScriptedStatusGateway;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\Payment\SpyOrderStatusMutation;
use Tests\Support\Payment\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Payment reconciliation use case (PAY-006; unit lane — first dedicated
 * coverage, session-18): the stored provider_reference column drives the
 * status inquiry, the legacy fake-redirect '?ref=' parse remains a
 * fallback, already-verified attempts are skipped, and a mismatched
 * amount is never trusted.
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
    }

    private function command(): ReconcilePayments
    {
        return new ReconcilePayments(
            $this->gateway,
            $this->orders,
            $this->orderStatus,
            $this->attempts,
            $this->transactions,
            $this->outbox,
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
            'status'           => $overrides['status'] ?? PaymentAttemptStatus::REDIRECTED->value,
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

        $this->gateway->statusScript['PAYPAL-ORD-123'] = new PaymentGatewayStatus(
            providerTxnId: 'CAPTURE-1',
            status: 'succeeded',
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
        );

        $result = $this->command()->reconcile();

        $this->assertSame(['scanned' => 1, 'synchronized' => 1, 'unresolved' => 0], $result);
        $this->assertSame(['PAYPAL-ORD-123'], $this->gateway->inquiredReferences, 'The STORED reference is the inquiry key.');

        $attempt = $this->attempts->find($attemptId);
        $this->assertNotNull($attempt);
        $this->assertSame(PaymentAttemptStatus::SUCCEEDED, $attempt->status);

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

    public function testLegacyAttemptWithoutStoredReferenceStillParsesTheFakeRedirect(): void
    {
        $this->seedAttempt([
            'provider'          => 'fake',
            'providerReference' => null,
            'redirectUrl'       => '/webhooks/fake/pay-sandbox?ref=fakesn-legacy-row',
        ]);

        $this->gateway->statusScript['fakesn-legacy-row'] = new PaymentGatewayStatus(
            providerTxnId: 'CAPTURE-LEGACY',
            status: 'succeeded',
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
        );

        $result = $this->command()->reconcile();

        $this->assertSame(['scanned' => 1, 'synchronized' => 1, 'unresolved' => 0], $result);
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

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            providerTxnId: 'CAPTURE-EARLIER',
            providerEventId: 'WH-EARLIER-1',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 09:00:00',
        ));

        $result = $this->command()->reconcile();

        $this->assertSame(['scanned' => 1, 'synchronized' => 0, 'unresolved' => 1], $result);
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

        $this->assertSame(['scanned' => 1, 'synchronized' => 0, 'unresolved' => 1], $result);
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

        $this->assertSame(['scanned' => 2, 'synchronized' => 0, 'unresolved' => 2], $result);
        $this->assertSame([], $this->orderStatus->paidOrderIds());

        foreach ([$unknown, $pending] as $attemptId) {
            $attempt = $this->attempts->find($attemptId);
            $this->assertNotNull($attempt);
            $this->assertNotSame(PaymentAttemptStatus::SUCCEEDED, $attempt->status);
        }

        $this->assertNull($this->transactions->findVerifiedForOrder(self::ORDER_ID));
    }
}
