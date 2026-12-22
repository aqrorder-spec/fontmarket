<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\InitiatePayment;
use Modules\Payment\Application\DTO\InitiatePaymentRequest;
use Modules\Payment\Domain\Exceptions\AmountMismatch;
use Modules\Payment\Domain\Exceptions\OrderNotPayable;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\Payment\SpyOutbox;
use Tests\Support\TestCase;

/**
 * Payment initiation use case (PAY-001/PAY-002; unit lane per
 * CONVENTIONS.md — frozen Order seam fakes + in-memory repositories).
 *
 * The command's transaction wrapper opens the shared SQLite tests
 * connection; no tables are required for these paths (the attempt
 * insert is captured by the in-memory repository fake).
 *
 * @covers PAY-001 PAY-002
 */
final class InitiatePaymentTest extends TestCase
{
    private const ORDER_ID = 5;

    private const ORDER_NUMBER = 'FM-PayTestOne00000000001';

    private const TOTAL_MINOR = 4500;

    private FakeOrderSnapshotQuery $orders;

    private InMemoryPaymentAttemptRepository $attempts;

    private FakePaymentGateway $gateway;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->orders   = new FakeOrderSnapshotQuery();
        $this->orders->add(self::ORDER_ID, self::ORDER_NUMBER, 'pending_payment', 7, 'USD', self::TOTAL_MINOR);

        $this->attempts = new InMemoryPaymentAttemptRepository();
        $this->gateway  = new FakePaymentGateway();
        $this->outbox   = new SpyOutbox();
        $this->audit    = new SpyAuditWriter();
    }

    private function command(): InitiatePayment
    {
        return new InitiatePayment(
            $this->orders,
            $this->gateway,
            $this->attempts,
            $this->outbox,
            $this->audit,
            new FixedClock(),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function request(array $overrides = []): InitiatePaymentRequest
    {
        return new InitiatePaymentRequest(
            orderId: (int) ($overrides['orderId'] ?? self::ORDER_ID),
            orderNumber: (string) ($overrides['orderNumber'] ?? self::ORDER_NUMBER),
            buyerId: (int) ($overrides['buyerId'] ?? 7),
            amountMinor: (int) ($overrides['amountMinor'] ?? self::TOTAL_MINOR),
            currency: (string) ($overrides['currency'] ?? 'USD'),
            returnUrl: (string) ($overrides['returnUrl'] ?? '/account/orders'),
            cancelUrl: $overrides['cancelUrl'] ?? '/cart',
            idempotencyKey: (string) ($overrides['idempotencyKey'] ?? 'pay-test-key-1'),
        );
    }

    // ----------------------------------------------------------------
    // PAY-001: amount/currency verified against the order snapshot
    // ----------------------------------------------------------------

    public function testRejectsAmountThatDoesNotMatchTheOrderSnapshot(): void
    {
        $this->expectException(AmountMismatch::class);

        $this->command()->initiate($this->request(['amountMinor' => self::TOTAL_MINOR - 1]));
    }

    public function testRejectsCurrencyThatDoesNotMatchTheOrderSnapshot(): void
    {
        $this->expectException(AmountMismatch::class);

        $this->command()->initiate($this->request(['currency' => 'EUR']));
    }

    /**
     * Marketplace allowlist (owner decision 2026-12-22: IDR/USD): an
     * order persisted in a currency outside the set (legacy/drifted row;
     * placement now gates this) never opens a payment session — fail
     * closed BEFORE the provider is ever consulted.
     */
    public function testRejectsOrderCurrencyOutsideTheMarketplaceSet(): void
    {
        $this->orders->add(8, 'FM-PayTestEur0000000001', 'pending_payment', 7, 'EUR', 3000);

        $this->expectException(\Modules\Payment\Domain\Exceptions\UnsupportedCurrency::class);

        $this->command()->initiate($this->request([
            'orderId'      => 8,
            'orderNumber'  => 'FM-PayTestEur0000000001',
            'amountMinor'  => 3000,
            'currency'     => 'EUR',
        ]));
    }

    // ----------------------------------------------------------------
    // PAY-001: pending_payment-only gate
    // ----------------------------------------------------------------

    public function testRejectsOrderAlreadyPaid(): void
    {
        $this->orders->add(6, 'FM-PayTestTwo00000000002', 'paid', 7, 'USD', self::TOTAL_MINOR);

        $this->expectException(OrderNotPayable::class);

        $this->command()->initiate($this->request(['orderId' => 6, 'orderNumber' => 'FM-PayTestTwo00000000002']));
    }

    public function testRejectsUnknownOrder(): void
    {
        $this->expectException(OrderNotPayable::class);

        $this->command()->initiate($this->request(['orderId' => 999]));
    }

    // ----------------------------------------------------------------
    // PAY-002: instruction, persistence, event, audit
    // ----------------------------------------------------------------

    public function testCreatesAttemptAndReturnsTheInstruction(): void
    {
        $instruction = $this->command()->initiate($this->request());

        $this->assertSame('fake', $instruction->provider);
        $this->assertMatchesRegularExpression('/^PA-[0-9A-Za-z]{22}$/', $instruction->attemptReference);
        $this->assertStringContainsString('/webhooks/fake/pay-sandbox?ref=', (string) $instruction->redirectUrl);
        $this->assertSame('initiated', $instruction->status);
        $this->assertSame('2026-12-19 12:00:00', $instruction->expiresAt);

        $stored = $this->attempts->findByIdempotencyKey('pay-test-key-1');

        $this->assertNotNull($stored);
        $this->assertSame($instruction->attemptReference, $stored->attemptRef);
        $this->assertSame(self::ORDER_ID, $stored->orderId);
        $this->assertSame(self::TOTAL_MINOR, $stored->amountMinor);
        $this->assertSame('USD', $stored->currency);
        $this->assertSame('initiated', $stored->statusValue());

        // session-18 regression: the gateway's session reference is
        // PERSISTED on the attempt row — the durable statusFor key the
        // reconciliation inquires by (a PayPal attempt previously had no
        // recoverable reference at all: the approve link carries '?token=',
        // never the '?ref=' the old parse looked for).
        $this->assertNotNull($stored->providerReference);
        $this->assertMatchesRegularExpression('/^fakesn-/', (string) $stored->providerReference);
        $this->assertStringContainsString(
            (string) $stored->providerReference,
            (string) $instruction->redirectUrl,
            'The stored provider reference is the same one the redirect URL carries.',
        );

        $this->assertSame(['payment.initiated'], $this->outbox->eventNames());
        $this->assertSame([1], $this->audit->targetIdsFor('payment.initiated'));
    }

    // ----------------------------------------------------------------
    // Idempotent re-initiation (no double attempt)
    // ----------------------------------------------------------------

    public function testSameIdempotencyKeyReturnsTheSameAttemptWithoutASecondInsert(): void
    {
        $first  = $this->command()->initiate($this->request());
        $second = $this->command()->initiate($this->request());

        $this->assertSame($first->attemptReference, $second->attemptReference);
        $this->assertSame($first->redirectUrl, $second->redirectUrl);
        $this->assertCount(1, $this->attempts->rows, 'A replayed idempotency key never creates a second attempt.');
        $this->assertCount(1, $this->outbox->events, 'The replay emits no second payment.initiated event.');
    }

    public function testIdempotencyKeyResolvingToAnotherOrderIsRefused(): void
    {
        $this->orders->add(6, 'FM-PayTestTwo00000000002', 'pending_payment', 7, 'USD', self::TOTAL_MINOR);

        $this->command()->initiate($this->request());

        $this->expectException(OrderNotPayable::class);

        $this->command()->initiate($this->request([
            'orderId'      => 6,
            'orderNumber'  => 'FM-PayTestTwo00000000002',
            'amountMinor'  => self::TOTAL_MINOR,
        ]));
    }
}
