<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Payment;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Payment\Application\Commands\InitiatePayment;
use Modules\Payment\Application\DTO\InitiatePaymentRequest;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use Modules\Payment\Infrastructure\Models\PaymentAttemptModel;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentAttemptRepository;
use Tests\Support\Payment\FakeOrderSnapshotQuery;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\PaymentTestDatabase;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\Payment\SpyOutbox;
use Tests\Support\TestCase;

/**
 * F-01 (financial P0 wave) — initiation atomicity on the REAL SQLite
 * lane with the REAL Database payment-attempt repository: the phase-A
 * intent row + the phase-B session record are each one AtomicTransaction,
 * and a phase-B effects failure (the outbox append) rolls the session
 * record back WITH the event + audit as one unit. The in-memory unit
 * fakes cannot prove rollback — only this lane can.
 *
 * @group Database
 *
 * @covers F-01 PAY-001 PAY-002
 */
final class InitiatePaymentAtomicityTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const ORDER_NUMBER = 'FM-InitAtomics01';
    private const TOTAL_MINOR  = 4500;
    private const KEY          = 'pay-atomic-key-1';

    private FakeOrderSnapshotQuery $orders;

    private DatabasePaymentAttemptRepository $attempts;

    private FakePaymentGateway $gateway;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentTestDatabase::stageAll([7]);

        $this->orderId = PaymentTestDatabase::order(7, self::ORDER_NUMBER, [
            'subtotal_minor' => self::TOTAL_MINOR,
            'total_minor'    => self::TOTAL_MINOR,
        ]);

        $this->orders = new FakeOrderSnapshotQuery();
        $this->orders->add($this->orderId, self::ORDER_NUMBER, 'pending_payment', 7, 'USD', self::TOTAL_MINOR);

        $this->attempts = new DatabasePaymentAttemptRepository(new PaymentAttemptModel());
        $this->gateway  = new FakePaymentGateway();
        $this->outbox   = new SpyOutbox();
        $this->audit    = new SpyAuditWriter();
    }

    protected function tearDown(): void
    {
        PaymentTestDatabase::regressAll();

        parent::tearDown();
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

    private function request(): InitiatePaymentRequest
    {
        return new InitiatePaymentRequest(
            orderId: $this->orderId,
            orderNumber: self::ORDER_NUMBER,
            buyerId: 7,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            returnUrl: '/account/orders',
            cancelUrl: '/cart',
            idempotencyKey: self::KEY,
        );
    }

    /**
     * @return array<string, mixed>|null the persisted attempt row by idempotency key
     */
    private function storedRow(): ?array
    {
        return db()->table('payment_attempts')
            ->where('idempotency_key', self::KEY)
            ->limit(1)
            ->get()
            ->getRowArray();
    }

    private function storedCount(): int
    {
        return db()->table('payment_attempts')
            ->where('idempotency_key', self::KEY)
            ->countAllResults();
    }

    public function testPhaseBWriteFailureRollsBackTheSessionRecordAsOneUnit(): void
    {
        // Phase B's outbox append fails AFTER the session record was
        // written — AtomicTransaction must roll the WHOLE phase back: the
        // durable intent row stays, its session fields do NOT.
        $this->outbox->failOnAppend = true;

        try {
            $this->command()->initiate($this->request());
            $this->fail('The scripted outbox failure must surface.');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('scripted outbox append failure', $failure->getMessage());
        }

        $row = $this->storedRow();

        $this->assertNotNull($row, 'The phase-A intent row is durable and survives the phase-B rollback.');
        $this->assertSame('initiated', $row['status']);
        $this->assertNull($row['provider_reference'], 'The session record rolled back with the event + audit as one unit.');
        $this->assertNull($row['redirect_url']);

        $this->assertSame([], $this->outbox->eventNames());
        $this->assertNotContains('payment.initiated', $this->audit->actions());
        $this->assertContains('payment.initiation_opened', $this->audit->actions());
    }

    public function testRetryAfterPhaseBRollbackCompletesOnTheSameRowWithoutDuplicates(): void
    {
        // First attempt: phase B rolls back (outbox failure).
        $this->outbox->failOnAppend = true;

        try {
            $this->command()->initiate($this->request());
            $this->fail('The scripted outbox failure must surface.');
        } catch (\RuntimeException) {
        }

        // Recovery: retry the SAME idempotency key — the provider dedups
        // the session, phase B re-runs, and the initiation completes on
        // the SAME row without any duplicate event.
        $this->outbox->failOnAppend = false;

        $instruction = $this->command()->initiate($this->request());

        $this->assertStringContainsString('ref=fakesn-', (string) $instruction->redirectUrl);

        $this->assertSame(1, $this->storedCount(), 'The retry never created a second attempt row.');

        $row = $this->storedRow();

        $this->assertNotNull($row);
        $this->assertNotNull($row['provider_reference']);
        $this->assertSame($row['provider_reference'], str_replace('/webhooks/fake/pay-sandbox?ref=', '', (string) $row['redirect_url']));

        $this->assertSame(['payment.initiated'], $this->outbox->eventNames(), 'Exactly one payment.initiated event after the recovery retry.');
        $this->assertSame([1], $this->audit->targetIdsFor('payment.initiated'));
    }

    public function testPhaseAWriteFailureLeavesNoAttemptRow(): void
    {
        // Phase A's audit write fails — the whole phase rolls back: NO
        // attempt row exists, and the provider is never called.
        $this->audit->failOnRecord = true;

        try {
            $this->command()->initiate($this->request());
            $this->fail('The scripted audit failure must surface.');
        } catch (\RuntimeException $failure) {
            $this->assertStringContainsString('scripted audit writer failure', $failure->getMessage());
        }

        $this->assertSame(0, $this->storedCount());
        $this->assertSame([], $this->outbox->eventNames());
    }

    public function testHappyPathPersistsTheSessionRecordOnTheRealRepository(): void
    {
        $instruction = $this->command()->initiate($this->request());

        $this->assertSame('initiated', $instruction->status);

        $row = $this->storedRow();

        $this->assertNotNull($row);
        $this->assertSame($this->orderId, (int) $row['order_id']);
        $this->assertSame(self::TOTAL_MINOR, (int) $row['amount_minor']);
        $this->assertNotNull($row['provider_reference']);
        $this->assertSame(['payment.initiated'], $this->outbox->eventNames());
        $this->assertSame([1], $this->audit->targetIdsFor('payment.initiated'));
    }
}
