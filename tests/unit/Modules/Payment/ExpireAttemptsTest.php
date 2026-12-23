<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\ExpireAttempts;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * Payment-attempt expiry for an expired order (F-02, financial P0 wave;
 * unit lane — the expiry sweep's payment-side half: the ordinary capture
 * window closes on BOTH sides of the order/payment boundary).
 *
 * @covers F-02 PAY-001
 */
final class ExpireAttemptsTest extends TestCase
{
    private const ORDER_ID = 5;

    private InMemoryPaymentAttemptRepository $attempts;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->attempts = new InMemoryPaymentAttemptRepository();
        $this->audit    = new SpyAuditWriter();
    }

    private function command(): ExpireAttempts
    {
        return new ExpireAttempts(
            $this->attempts,
            $this->audit,
            new \Tests\Support\Payment\FixedClock(),
        );
    }

    /** @param array<string, mixed> $overrides */
    private function seedAttempt(array $overrides = []): int
    {
        static $sequence = 0;
        $sequence++;

        $row = [
            'id'               => $sequence,
            'attempt_ref'      => 'PA-exp' . str_pad((string) $sequence, 19, '0', STR_PAD_LEFT),
            'order_id'         => $overrides['orderId'] ?? self::ORDER_ID,
            'provider'         => $overrides['provider'] ?? 'fake',
            'provider_reference' => $overrides['providerReference'] ?? 'fakesn-exp-' . $sequence,
            'amount_minor'    => $overrides['amountMinor'] ?? 4500,
            'currency'        => $overrides['currency'] ?? 'USD',
            'status'           => $overrides['status'] ?? PaymentAttemptStatus::INITIATED->value,
            'redirect_url'    => '/webhooks/fake/pay-sandbox?ref=fakesn-exp-' . $sequence,
            'return_url'      => '/account/orders',
            'cancel_url'      => null,
            'idempotency_key' => 'exp-key-' . $sequence,
            'created_at'      => '2026-12-18 08:00:00',
            'updated_at'      => '2026-12-18 08:00:00',
            'expires_at'      => '2026-12-19 08:00:00',
        ];

        $this->attempts->rows[(int) $row['id']] = PaymentAttempt::fromRow($row);

        return (int) $row['id'];
    }

    public function testTheSweepExpiresTheStillOpenAttemptOfAnExpiredOrder(): void
    {
        $attemptId = $this->seedAttempt();

        $expired = $this->command()->expireForOrder(self::ORDER_ID);

        $this->assertTrue($expired);
        $this->assertSame(PaymentAttemptStatus::EXPIRED, $this->attempts->find($attemptId)?->status);
        $this->assertNotEmpty($this->audit->targetIdsFor('payment.attempt_expired'));
    }

    public function testARedirectedAttemptIsAlsoClosed(): void
    {
        $attemptId = $this->seedAttempt(['status' => PaymentAttemptStatus::REDIRECTED->value]);

        $this->assertTrue($this->command()->expireForOrder(self::ORDER_ID));
        $this->assertSame(PaymentAttemptStatus::EXPIRED, $this->attempts->find($attemptId)?->status);
    }

    public function testTheSweepIsIdempotentOnTerminalAttempts(): void
    {
        $this->seedAttempt();

        $this->assertTrue($this->command()->expireForOrder(self::ORDER_ID));
        $this->assertFalse($this->command()->expireForOrder(self::ORDER_ID), 'A second sweep run is a no-op, never a crash.');
    }

    public function testTerminalAttemptsStayUntouched(): void
    {
        $succeeded = $this->seedAttempt(['status' => PaymentAttemptStatus::SUCCEEDED->value]);

        $this->assertFalse($this->command()->expireForOrder(self::ORDER_ID));
        $this->assertSame(PaymentAttemptStatus::SUCCEEDED, $this->attempts->find($succeeded)?->status);
    }

    public function testAnOrderWithoutAttemptsClosesWithoutEffect(): void
    {
        $this->assertFalse($this->command()->expireForOrder(99));
    }

    public function testTheSweepTargetsOnlyTheOrdersLatestAttempt(): void
    {
        $this->seedAttempt(); // older attempt on the order
        $latest = $this->seedAttempt();

        $this->assertTrue($this->command()->expireForOrder(self::ORDER_ID));
        $this->assertSame(PaymentAttemptStatus::EXPIRED, $this->attempts->find($latest)?->status);
    }
}
