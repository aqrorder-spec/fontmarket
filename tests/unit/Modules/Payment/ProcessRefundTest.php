<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\ProcessRefund;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Domain\Exceptions\OrderNotPayable;
use Modules\Payment\Domain\Exceptions\RefundNotPossible;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
use Tests\Support\Payment\InMemoryPaymentTransactionRepository;
use Tests\Support\Payment\InMemoryRefundRepository;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\Payment\SpyOrderStatusMutation;
use Tests\Support\Payment\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Refund processing use case (PAY-007; unit lane — frozen Order seam
 * spies + in-memory repositories + the real fake gateway).
 *
 * @covers PAY-007
 */
final class ProcessRefundTest extends TestCase
{
    private const ORDER_ID = 5;

    private const ORDER_NUMBER = 'FM-PayRefundTest0000001';

    private const TOTAL_MINOR = 4500;

    private FakeOrderSnapshotQuery $orders;

    private SpyOrderStatusMutation $orderStatus;

    private InMemoryPaymentTransactionRepository $transactions;

    private InMemoryRefundRepository $refunds;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private int $verifiedTransactionId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders   = new FakeOrderSnapshotQuery();
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'paid', 7, 'USD', self::TOTAL_MINOR);

        $this->orderStatus   = new SpyOrderStatusMutation();
        $this->transactions = new InMemoryPaymentTransactionRepository();
        $this->refunds      = new InMemoryRefundRepository();
        $this->outbox       = new SpyOutbox();
        $this->audit        = new SpyAuditWriter();

        // The verified transaction the refunds draw against.
        $attempts = new InMemoryPaymentAttemptRepository();
        $attemptId = $attempts->insert(PaymentAttempt::initiate(
            attemptRef: 'PA-000000000000000000pay1',
            orderId: self::ORDER_ID,
            provider: 'fake',
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            redirectUrl: '/webhooks/fake/pay-sandbox?ref=fakesn-x',
            returnUrl: '/account/orders',
            cancelUrl: null,
            idempotencyKey: 'pay-refund-key-1',
            expiresAt: '2026-12-19 12:00:00',
        ));

        $this->verifiedTransactionId = $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-refund-basis',
            providerEventId: 'evt-refund-basis',
            orderId: self::ORDER_ID,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:00:00',
        ));
    }

    private function command(): ProcessRefund
    {
        return new ProcessRefund(
            $this->orders,
            new FakePaymentGateway(),
            $this->transactions,
            $this->refunds,
            new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                $this->transactions,
                new \Tests\Support\Payment\InMemoryPaymentWebhookEventRepository(),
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

    // ----------------------------------------------------------------
    // Preconditions (PAY-007)
    // ----------------------------------------------------------------

    public function testRefundWithoutVerifiedTransactionIsRefused(): void
    {
        $this->orders->add(6, 'FM-PayRefundTest0000002', 'paid', 7, 'USD', 1000);

        $this->expectException(RefundNotPossible::class);

        $this->command()->handle(9, 6, 1000, 'no transaction');
    }

    public function testRefundOnNonPaidOrderIsRefused(): void
    {
        $this->orders->add(6, 'FM-PayRefundTest0000002', 'pending_payment', 7, 'USD', 1000);

        $this->expectException(RefundNotPossible::class);

        $this->command()->handle(9, 6, 1000, 'not paid');
    }

    public function testUnknownOrderIsRefused(): void
    {
        $this->expectException(OrderNotPayable::class);

        $this->command()->handle(9, 999, 1000, 'missing');
    }

    public function testOverRefundIsRefused(): void
    {
        $this->expectException(RefundNotPossible::class);

        $this->command()->handle(9, self::ORDER_ID, self::TOTAL_MINOR + 1, 'too much');
    }

    // ----------------------------------------------------------------
    // The refund as a SEPARATE movement (PAY-007)
    // ----------------------------------------------------------------

    public function testFullRefundBooksASeparateMovementAndMarksTheOrderRefunded(): void
    {
        $view = $this->command()->handle(9, self::ORDER_ID, self::TOTAL_MINOR, 'buyer request');

        $this->assertSame(RefundStatus::PROCESSED->value, $view->status);
        $this->assertMatchesRegularExpression('/^RF-[0-9A-Za-z]{22}$/', $view->refundRef);

        $this->assertSame([self::ORDER_ID], $this->orderStatus->fullyRefundedOrderIds());
        $this->assertSame([], $this->orderStatus->partiallyRefundedOrderIds());

        $refund = $this->refunds->find($view->refundId);
        $this->assertNotNull($refund);
        $this->assertSame(RefundStatus::PROCESSED, $refund->status);
        $this->assertSame(9, $refund->actorId, 'The explicit actor id lands on the refund row for the audit trail.');
        $this->assertSame('buyer request', $refund->reason);

        $this->assertSame(['finance.refund_processed'], $this->outbox->eventNames());
        $this->assertNotEmpty($this->audit->targetIdsFor('finance.refund_requested'));
        $this->assertNotEmpty($this->audit->targetIdsFor('finance.refund_processed'));
    }

    public function testPartialRefundMarksTheOrderPartiallyRefunded(): void
    {
        $view = $this->command()->handle(9, self::ORDER_ID, 1000, 'goodwill');

        $this->assertSame('processed', $view->status);
        $this->assertSame([self::ORDER_ID], $this->orderStatus->partiallyRefundedOrderIds());
        $this->assertSame([], $this->orderStatus->fullyRefundedOrderIds());
    }

    // ----------------------------------------------------------------
    // F-04 (financial P0 wave): the serialized refund-cap reservation
    // ----------------------------------------------------------------

    /**
     * Seed an OPEN manual refund reservation (the shape a concurrent
     * refund operation leaves behind — requested, provider refund id
     * not yet recorded).
     */
    private function seedOpenReservation(int $amountMinor): int
    {
        return $this->refunds->insert(\Modules\Payment\Domain\Entities\Refund::request(
            refundRef: 'RF-' . str_pad((string) random_int(1, 999999999), 22, '0', STR_PAD_LEFT),
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            amountMinor: $amountMinor,
            currency: 'USD',
            provider: 'fake',
            reason: 'in-flight concurrent refund',
            actorId: 9,
        ));
    }

    public function testAnInFlightReservationConsumesTheCapEvenUnprocessed(): void
    {
        // A concurrent refund operation reserved 3000 (requested, not yet
        // processed); a SECOND refund of 2000 would push the cumulative
        // reservation past the captured 4500 — refused inside the
        // serialized boundary, provider never called.
        $this->seedOpenReservation(3000);

        try {
            $this->command()->handle(9, self::ORDER_ID, 2000, 'second');
            $this->fail('The over-cap refund must be refused against the in-flight reservation.');
        } catch (RefundNotPossible $refused) {
            $this->assertStringContainsString('refunded', $refused->getMessage());
        }

        // Nothing new was reserved.
        $this->assertCount(1, $this->refunds->rows);
    }

    public function testTwoRefundsThatFitUnderTheCapBothSucceed(): void
    {
        // 2500 + 2000 == 4500: the second sees the first's reservation
        // and still fits the unrefunded remainder exactly.
        $this->seedOpenReservation(2500);

        $view = $this->command()->handle(9, self::ORDER_ID, 2000, 'fits');

        $this->assertSame('processed', $view->status);
        $this->assertCount(2, $this->refunds->rows);
        $this->assertSame(4500, $this->refunds->refundedTotalMinorFor($this->verifiedTransactionId));
    }

    public function testTransportFailureKeepsTheReservationOpen(): void
    {
        // The provider call fails AFTER the reservation was durably
        // committed — an ambiguous outcome (e.g. a timeout) never
        // releases capacity; the row stays 'requested' (conservative:
        // over-reservation is safe, under-reservation is not).
        $command = new ProcessRefund(
            $this->orders,
            new FailingRefundGateway(),
            $this->transactions,
            $this->refunds,
            new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                $this->transactions,
                new \Tests\Support\Payment\InMemoryPaymentWebhookEventRepository(),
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

        try {
            $command->handle(9, self::ORDER_ID, 1000, 'ambiguous');
            $this->fail('The transport failure must surface.');
        } catch (\Modules\Payment\Domain\Exceptions\GatewayUnavailable) {
        }

        $open = $this->refunds->findOpenForTransaction($this->verifiedTransactionId);

        $this->assertCount(1, $open, 'The reservation stays OPEN — an ambiguous provider outcome never releases capacity.');
        $this->assertSame('requested', $open[0]->statusValue());

        // And the held reservation still consumes the cap for a later
        // refund that would over-commit.
        try {
            $this->command()->handle(9, self::ORDER_ID, self::TOTAL_MINOR, 'would over-commit');
            $this->fail('The held reservation must still bound later refunds.');
        } catch (RefundNotPossible) {
        }
    }

    public function testTheOriginalVerifiedTransactionStandsUntouched(): void
    {
        $this->command()->handle(9, self::ORDER_ID, 1000, 'partial');

        $transaction = $this->transactions->findVerifiedForOrder(self::ORDER_ID);

        $this->assertNotNull($transaction, 'The original verified transaction row is never deleted.');
        $this->assertSame('ftxn-refund-basis', $transaction->providerTxnId);
        $this->assertSame(self::TOTAL_MINOR, $transaction->amountMinor, 'The original money row is never rewritten.');
    }

    // ----------------------------------------------------------------
    // Cumulative-refund bound (PAY-002, wave 3)
    // ----------------------------------------------------------------

    public function testASecondPartialRefundPastTheCumulativeBoundIsRefused(): void
    {
        // First partial refund of 2500 of the 4500 paid total succeeds.
        $first = $this->command()->handle(9, self::ORDER_ID, 2500, 'first partial');

        $this->assertSame('processed', $first->status);
        $this->assertSame(2500, $this->refunds->refundedTotalMinorFor($this->verifiedTransactionId));

        // The remaining unrefunded slice is 2000 — a second refund of
        // 2001 would push the cumulative total past the paid amount.
        $this->expectException(RefundNotPossible::class);
        $this->expectExceptionMessage('already-refunded 2500');

        $this->command()->handle(9, self::ORDER_ID, 2001, 'over the remainder');
    }

    public function testARejectedRefundReleasesItsReservation(): void
    {
        // A rejected refund row reserves nothing (audit PAY-002 wave 3:
        // the reservation model — rejection releases the money).
        $this->refunds->insert(Refund::request(
            refundRef: 'RF-000000000000000000rrj1',
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            amountMinor: 2500,
            currency: 'USD',
            provider: 'fake',
            reason: 'stale request',
            actorId: 9,
        ));
        $rejectedId = $this->refunds->insert(Refund::request(
            refundRef: 'RF-000000000000000000rrj2',
            paymentTransactionId: $this->verifiedTransactionId,
            orderId: self::ORDER_ID,
            amountMinor: 2500,
            currency: 'USD',
            provider: 'fake',
            reason: 'stale request',
            actorId: 9,
        ));
        $this->refunds->updateStatus($rejectedId, RefundStatus::REJECTED, null, null);

        $this->assertSame(2500, $this->refunds->refundedTotalMinorFor($this->verifiedTransactionId));

        // The full remaining slice (4500 - 2500 reserved) is refundable.
        $second = $this->command()->handle(9, self::ORDER_ID, 2000, 'the remainder');

        $this->assertSame('processed', $second->status);
    }
}

/**
 * F-04 lane double: a gateway whose refund transport ALWAYS fails (the
 * ambiguous-outcome posture — reservation stays open).
 */
final class FailingRefundGateway implements \Modules\Payment\Domain\Contracts\PaymentGatewayInterface
{
    public function provider(): string
    {
        return 'fake';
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

    public function refund(\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest $request): \Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult
    {
        throw new \RuntimeException('provider refund transport failed (ambiguous)');
    }

    public function refundResource(string $providerRefundId): ?\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource
    {
        throw new \LogicException('not used in this lane');
    }

    public function statusFor(string $providerReference): ?\Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus
    {
        return null;
    }
}
