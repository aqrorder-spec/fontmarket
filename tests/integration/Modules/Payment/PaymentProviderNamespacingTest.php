<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Payment;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Payment\Infrastructure\Models\PaymentTransactionModel;
use Modules\Payment\Infrastructure\Models\PaymentWebhookEventModel;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentTransactionRepository;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentWebhookEventRepository;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\PaymentTestDatabase;
use Tests\Support\TestCase;

/**
 * ADR-0028 payment provider namespacing (audit DB-PAY-001 @ a9d1743c) on
 * the SQLite tests lane: the composite UNIQUE indexes anchor identities
 * PER PROVIDER — the same provider_txn_id under two providers coexists
 * (two real-world movements), the same id under ONE provider is
 * rejected; webhook event intake has the same per-provider semantics;
 * the repository lookup is provider-scoped.
 *
 * @group Database
 *
 * @covers PAY-003 PAY-004 (ADR-0028 DB-PAY-001)
 */
final class PaymentProviderNamespacingTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER = 7;

    private DatabasePaymentTransactionRepository $transactions;

    private DatabasePaymentWebhookEventRepository $webhookEvents;

    private int $orderId;

    private int $fakeAttemptId;

    private int $paypalAttemptId;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentTestDatabase::stageAll([self::BUYER]);

        $this->orderId = PaymentTestDatabase::order(self::BUYER, 'FM-Namespacing0000001', [
            'subtotal_minor' => 4500,
            'total_minor'    => 4500,
        ]);

        // Two attempts with DIFFERENT providers for the same order shape
        // (a retry may legitimately cross providers).
        $this->fakeAttemptId   = PaymentTestDatabase::attempt($this->orderId, 'ns-fake-1', ['provider' => 'fake']);
        $this->paypalAttemptId = PaymentTestDatabase::attempt($this->orderId, 'ns-pay-1', ['provider' => 'paypal']);

        $this->transactions   = new DatabasePaymentTransactionRepository(new PaymentTransactionModel(), new FixedClock());
        $this->webhookEvents  = new DatabasePaymentWebhookEventRepository(new PaymentWebhookEventModel(), new FixedClock());
    }

    protected function tearDown(): void
    {
        PaymentTestDatabase::regressAll();

        parent::tearDown();
    }

    public function testSameTxnIdUnderDifferentProvidersCoexists(): void
    {
        db()->table('payment_transactions')->insert([
            'attempt_id'   => $this->fakeAttemptId,
            'provider'      => 'fake',
            'provider_txn_id' => 'SHARED-TXN-9',
            'order_id'     => $this->orderId,
            'amount_minor'  => 4500,
            'currency'      => 'USD',
            'status'        => 'verified',
            'verified_at'   => '2026-12-23 11:00:00',
            'created_at'    => '2026-12-23 11:00:00',
        ]);

        // The old GLOBAL unique would have rejected this row outright —
        // under the composite (provider, provider_txn_id) it is a distinct
        // real-world movement and coexists.
        db()->table('payment_transactions')->insert([
            'attempt_id'   => $this->paypalAttemptId,
            'provider'      => 'paypal',
            'provider_txn_id' => 'SHARED-TXN-9',
            'order_id'     => $this->orderId,
            'amount_minor'  => 4500,
            'currency'      => 'USD',
            'status'        => 'verified',
            'verified_at'   => '2026-12-23 11:05:00',
            'created_at'    => '2026-12-23 11:05:00',
        ]);

        $this->assertSame(2, db()->table('payment_transactions')->where('provider_txn_id', 'SHARED-TXN-9')->countAllResults());
    }

    public function testSameTxnIdUnderOneProviderIsRejected(): void
    {
        $insertRow = [
            'provider_txn_id' => 'SHARED-TXN-10',
            'order_id'        => $this->orderId,
            'amount_minor'    => 4500,
            'currency'        => 'USD',
            'status'          => 'verified',
            'verified_at'     => '2026-12-23 11:10:00',
            'created_at'      => '2026-12-23 11:10:00',
        ];

        db()->table('payment_transactions')->insert($insertRow + [
            'attempt_id' => $this->fakeAttemptId,
            'provider'   => 'fake',
        ]);

        try {
            db()->table('payment_transactions')->insert($insertRow + [
                'attempt_id' => $this->paypalAttemptId,
                'provider'   => 'fake',
            ]);
            self::fail('The same provider_txn_id under ONE provider must be rejected by the composite unique.');
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            // Expected physical rejection.
        }

        $this->assertSame(1, db()->table('payment_transactions')->where('provider_txn_id', 'SHARED-TXN-10')->countAllResults());
    }

    public function testProviderScopedLookupAnswersOnlyWithinTheProvider(): void
    {
        db()->table('payment_transactions')->insert([
            'attempt_id'   => $this->paypalAttemptId,
            'provider'      => 'paypal',
            'provider_txn_id' => 'NS-TXN-PAYPAL',
            'order_id'     => $this->orderId,
            'amount_minor'  => 4500,
            'currency'      => 'USD',
            'status'        => 'verified',
            'verified_at'   => '2026-12-23 11:15:00',
            'created_at'    => '2026-12-23 11:15:00',
        ]);

        $found    = $this->transactions->findByProviderTxnId('paypal', 'NS-TXN-PAYPAL');
        $notFound = $this->transactions->findByProviderTxnId('fake', 'NS-TXN-PAYPAL');

        $this->assertNotNull($found);
        $this->assertSame('paypal', $found->provider);
        $this->assertNull($notFound, 'The lookup is provider-scoped (ADR-0028).');
    }

    public function testWebhookEventIdIsIdempotentPerProvider(): void
    {
        db()->table('payment_webhook_events')->insert([
            'provider'         => 'fake',
            'provider_event_id' => 'SHARED-EVT-7',
            'event_type'       => 'payment_succeeded',
            'payload_redacted' => '{}',
            'signature_valid'  => 1,
            'received_at'      => '2026-12-23 11:20:00',
        ]);

        // Same event id under a DIFFERENT provider: a distinct delivery.
        db()->table('payment_webhook_events')->insert([
            'provider'         => 'paypal',
            'provider_event_id' => 'SHARED-EVT-7',
            'event_type'       => 'PAYMENT.CAPTURE.COMPLETED',
            'payload_redacted' => '{}',
            'signature_valid'  => 1,
            'received_at'      => '2026-12-23 11:21:00',
        ]);

        try {
            db()->table('payment_webhook_events')->insert([
                'provider'         => 'fake',
                'provider_event_id' => 'SHARED-EVT-7',
                'event_type'       => 'payment_succeeded',
                'payload_redacted' => '{}',
                'signature_valid'  => 1,
                'received_at'      => '2026-12-23 11:22:00',
            ]);
            self::fail('A replayed provider_event_id under ONE provider must be rejected.');
        } catch (\CodeIgniter\Database\Exceptions\DatabaseException) {
            // Expected physical rejection (invariant 6 per provider).
        }

        $this->assertSame(2, db()->table('payment_webhook_events')->where('provider_event_id', 'SHARED-EVT-7')->countAllResults());
    }
}
