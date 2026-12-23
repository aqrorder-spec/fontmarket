<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Queries\PaymentStatusQuery;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Tests\Support\Payment\InMemoryPaymentAttemptRepository;
use Tests\Support\Payment\InMemoryPaymentTransactionRepository;
use Tests\Support\TestCase;

/**
 * Payment status read seam (PAY-005; PaymentStatusQueryInterface
 * implementation): latest attempt + its transaction status; null when
 * the order has no attempt.
 *
 * @covers PAY-005
 */
final class PaymentStatusQueryTest extends TestCase
{
    private InMemoryPaymentAttemptRepository $attempts;

    private InMemoryPaymentTransactionRepository $transactions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->attempts     = new InMemoryPaymentAttemptRepository();
        $this->transactions = new InMemoryPaymentTransactionRepository();
    }

    private function query(): PaymentStatusQuery
    {
        return new PaymentStatusQuery($this->attempts, $this->transactions);
    }

    private function attemptFor(int $orderId, int $amountMinor = 4500): int
    {
        static $sequence = 0;

        return $this->attempts->insert(PaymentAttempt::initiate(
            attemptRef: 'PA-' . str_pad((string) (++$sequence), 22, '0'),
            orderId: $orderId,
            provider: 'fake',
            amountMinor: $amountMinor,
            currency: 'USD',
            redirectUrl: '/webhooks/fake/pay-sandbox?ref=fakesn-q',
            returnUrl: '/account/orders',
            cancelUrl: null,
            idempotencyKey: 'pay-status-key-' . $sequence,
            expiresAt: '2026-12-19 12:00:00',
        ));
    }

    public function testReturnsNullWithoutAnAttempt(): void
    {
        $this->assertNull($this->query()->statusForOrder(42));
    }

    public function testReportsTheLatestAttemptAndItsTransactionStatus(): void
    {
        $attemptId = $this->attemptFor(5);

        // No transaction yet: transactionStatus stays null.
        $view = $this->query()->statusForOrder(5);

        $this->assertNotNull($view);
        $this->assertSame(5, $view->orderId);
        $this->assertSame('fake', $view->provider);
        $this->assertSame('initiated', $view->attemptStatus);
        $this->assertNull($view->transactionStatus);
        $this->assertSame(4500, $view->amountMinor);
        $this->assertSame('USD', $view->currency);

        $this->transactions->insert(PaymentTransaction::recordVerified(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: 'ftxn-q-1',
            providerEventId: 'evt-q-1',
            orderId: 5,
            amountMinor: 4500,
            currency: 'USD',
            verifiedAt: '2026-12-18 12:05:00',
        ));

        $view = $this->query()->statusForOrder(5);

        $this->assertSame('initiated', $view->attemptStatus);
        $this->assertSame('verified', $view->transactionStatus);
    }

    public function testTheNewestAttemptWins(): void
    {
        $first  = $this->attemptFor(5, 1000);
        $second = $this->attemptFor(5, 2000);

        $view = $this->query()->statusForOrder(5);

        $this->assertSame($this->attempts->find($second)->attemptRef, $view->attemptReference);
        $this->assertSame(2000, $view->amountMinor);

        $this->assertNotSame($this->attempts->find($first)->attemptRef, $view->attemptReference);
    }
}
