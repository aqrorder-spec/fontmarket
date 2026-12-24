<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\InitiatePayment;
use Modules\Payment\Application\DTO\InitiatePaymentRequest;
use Modules\Payment\Domain\Exceptions\AmountMismatch;
use Modules\Payment\Domain\Exceptions\GatewayUnavailable;
use Modules\Payment\Domain\Exceptions\OrderNotPayable;
use Modules\Payment\Domain\Exceptions\PaymentInitiationAmbiguous;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Infrastructure\Adapters\FakePaymentGateway;
use CodeIgniter\Database\BaseConnection;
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

    private function command(
        ?PaymentGatewayInterface $gateway = null,
        ?BaseConnection $connection = null,
    ): InitiatePayment {
        return new InitiatePayment(
            $this->orders,
            $gateway ?? $this->gateway,
            $this->attempts,
            $this->outbox,
            $this->audit,
            new FixedClock(),
            $connection,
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

    // ----------------------------------------------------------------
    // F-01 (financial P0 wave): durable pre-call intent + confirmed
    // commit before any success answer + ambiguous recovery
    // ----------------------------------------------------------------

    public function testIntentRowIsDurableBeforeTheProviderCallAndFailureIsNotSuccess(): void
    {
        $gateway = new ScriptedCreateGateway();
        $gateway->createFailure = new \RuntimeException('provider unreachable');

        $command = $this->command(gateway: $gateway);

        try {
            $command->initiate($this->request());
            $this->fail('A provider failure must surface GatewayUnavailable, never a success result.');
        } catch (GatewayUnavailable $unavailable) {
            $this->assertStringContainsString('provider unreachable', $unavailable->getMessage());
        }

        // The durable phase-A intent row exists BEFORE the provider call
        // — the local anchor a webhook/recovery resolves against.
        $stored = $this->attempts->findByIdempotencyKey('pay-test-key-1');

        $this->assertNotNull($stored, 'The intent row must be durably committed before the provider call.');
        $this->assertSame('initiated', $stored->statusValue());
        $this->assertNull($stored->providerReference, 'A failed provider call leaves no session reference.');
        $this->assertSame([], $this->outbox->eventNames(), 'No payment.initiated event for a failed provider call.');

        $actions = $this->audit->actions();

        $this->assertContains('payment.initiation_opened', $actions);
        $this->assertContains('payment.initiation_failed', $actions);
        $this->assertNotContains('payment.initiated', $actions);
    }

    public function testRetryAfterProviderFailureReopensTheSameAttemptWithOneProviderSession(): void
    {
        $gateway = new ScriptedCreateGateway();
        $gateway->createFailure = new \RuntimeException('provider unreachable');

        try {
            $this->command(gateway: $gateway)->initiate($this->request());
            $this->fail('First call must fail.');
        } catch (GatewayUnavailable) {
        }

        // Provider recovers; the SAME key retries.
        $gateway->createFailure = null;

        $instruction = $this->command(gateway: $gateway)->initiate($this->request());

        $this->assertStringContainsString('ref=fakesn-', (string) $instruction->redirectUrl);
        $this->assertSame('initiated', $instruction->status);

        // One attempt row, one provider session, one event — the retry
        // re-opened the SAME logical payment (adapter dedup by key).
        $this->assertCount(1, $this->attempts->rows);
        $this->assertSame(2, $gateway->createPaymentCalls, 'The retry re-called the provider exactly once more.');
        $this->assertCount(1, $gateway->distinctSessionReferences(), 'Both createPayment calls answered the SAME session reference.');

        $stored = $this->attempts->findByIdempotencyKey('pay-test-key-1');

        $this->assertNotNull($stored);
        $this->assertNotNull($stored->providerReference);
        $this->assertSame(['payment.initiated'], $this->outbox->eventNames());
        $this->assertSame([1], $this->audit->targetIdsFor('payment.initiated'));
    }

    public function testRefusedTransactionOpenReturnsNoInstructionAndNeverCallsTheProvider(): void
    {
        $gateway = new ScriptedCreateGateway();

        $command = $this->command(
            gateway: $gateway,
            connection: CommitScriptConnection::make(beginResult: false),
        );

        try {
            $command->initiate($this->request());
            $this->fail('A refused transaction open must surface the typed failure.');
        } catch (\Common\Tx\TransactionFailure $failure) {
            $this->assertStringContainsString('could not be opened', $failure->getMessage());
        }

        $this->assertSame(0, $gateway->createPaymentCalls, 'No provider call before a confirmed local commit.');
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertCount(0, $this->attempts->rows);
    }

    public function testAmbiguousPhaseBCommitRecoversByRereadWithoutDuplicates(): void
    {
        // Commit script: phase A commits; phase B's FIRST commit throws
        // (ambiguous — the effects may have landed); the recovery re-read
        // by idempotency key finds the reference landed and answers the
        // instruction WITHOUT a second event.
        $connection = CommitScriptConnection::make(
            commitScript: [true, new \RuntimeException('commit ack lost')],
        );

        $instruction = $this->command(connection: $connection)->initiate($this->request());

        $this->assertStringContainsString('ref=fakesn-', (string) $instruction->redirectUrl);
        $this->assertSame('initiated', $instruction->status);

        // Recovery answered from the landed row — exactly one event, one
        // audit row, one attempt row: the ambiguous commit produced no
        // duplicate anything.
        $this->assertCount(1, $this->attempts->rows);
        $this->assertSame(['payment.initiated'], $this->outbox->eventNames());
        $this->assertSame([1], $this->audit->targetIdsFor('payment.initiated'));
    }

    public function testSecondUnconfirmedCommitSurfacesTypedAmbiguousNeverSuccess(): void
    {
        // Both phase-B commits throw AND the database kept no effects
        // (rollback landed): the recovery re-run fails again — the typed
        // PaymentInitiationAmbiguous surfaces (visible, recoverable by
        // retry-with-same-key / reconciliation), never a normal success.
        $connection = CommitScriptConnection::make(
            commitScript: [
                true,
                new \RuntimeException('commit ack lost'),
                new \RuntimeException('commit ack lost again'),
            ],
        );

        $this->attempts->suppressRecordSession = true;

        try {
            $this->command(connection: $connection)->initiate($this->request());
            $this->fail('A second unconfirmed commit must never return a normal success.');
        } catch (PaymentInitiationAmbiguous $ambiguous) {
            $this->assertStringContainsString('pay-test-key-1', $ambiguous->getMessage());
            $this->assertStringContainsString('retry the initiation with the same key', $ambiguous->getMessage());
        }

        $stored = $this->attempts->findByIdempotencyKey('pay-test-key-1');

        $this->assertNotNull($stored, 'The durable phase-A intent row still anchors recovery.');
        $this->assertNull($stored->providerReference);
        $this->assertSame([], $this->outbox->eventNames());
        $this->assertNotContains('payment.initiated', $this->audit->actions());
    }

    public function testCreatePaymentWithTheSameIdempotencyKeyReusesTheProviderSession(): void
    {
        // F-01 adapter contract (fake mirrors PayPal's request-id dedup):
        // a repeated createPayment for the SAME key answers the SAME
        // session — one provider payment per initiation operation.
        $first  = $this->gateway->createPayment($this->gatewayRequest());
        $second = $this->gateway->createPayment($this->gatewayRequest());

        $this->assertSame($first->reference, $second->reference);
        $this->assertSame($first->redirectUrl, $second->redirectUrl);
    }

    /**
     * Gateway request builder for the direct adapter-dedup lane above.
     */
    private function gatewayRequest(): \Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest
    {
        return new \Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest(
            orderId: self::ORDER_ID,
            orderNumber: self::ORDER_NUMBER,
            amountMinor: self::TOTAL_MINOR,
            currency: 'USD',
            returnUrl: '/account/orders',
            cancelUrl: '/cart',
            idempotencyKey: 'pay-test-key-1',
        );
    }
}

/**
 * F-01 lane double: a FakePaymentGateway delegate whose createPayment can
 * be scripted to fail and which counts every call + the distinct session
 * references handed back (the retry-dedup assertion's basis).
 */
final class ScriptedCreateGateway implements \Modules\Payment\Domain\Contracts\PaymentGatewayInterface
{
    public ?\Throwable $createFailure = null;

    public int $createPaymentCalls = 0;

    /** @var list<string> */
    private array $sessionReferences = [];

    public function __construct(private readonly \Modules\Payment\Infrastructure\Adapters\FakePaymentGateway $inner = new \Modules\Payment\Infrastructure\Adapters\FakePaymentGateway())
    {
    }

    /** @return list<string> the distinct session references createPayment returned */
    public function distinctSessionReferences(): array
    {
        return array_values(array_unique($this->sessionReferences));
    }

    public function provider(): string
    {
        return 'fake';
    }

    public function createPayment(\Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayRequest $request): \Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayResult
    {
        $this->createPaymentCalls++;

        if ($this->createFailure !== null) {
            throw $this->createFailure;
        }

        $result = $this->inner->createPayment($request);

        $this->sessionReferences[] = $result->reference;

        return $result;
    }

    public function capture(string $providerReference, string $idempotencyKey): \Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus
    {
        return $this->inner->capture($providerReference, $idempotencyKey);
    }

    public function verifyWebhook(\Modules\Payment\Domain\Contracts\Gateway\IncomingWebhook $webhook): \Modules\Payment\Domain\Contracts\Gateway\VerifiedPaymentEvent
    {
        return $this->inner->verifyWebhook($webhook);
    }

    public function refund(\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayRequest $request): \Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResult
    {
        return $this->inner->refund($request);
    }

    public function refundResource(string $providerRefundId): ?\Modules\Payment\Domain\Contracts\Gateway\RefundGatewayResource
    {
        return $this->inner->refundResource($providerRefundId);
    }

    public function statusFor(string $providerReference): ?\Modules\Payment\Domain\Contracts\Gateway\PaymentGatewayStatus
    {
        return $this->inner->statusFor($providerReference);
    }
}

/**
 * F-01 lane double: a scriptable SQLite3 connection — begin result and a
 * PER-COMMIT script (true / false / Throwable) so the command's phase
 * boundaries can deterministically hit the typed AtomicTransaction arms
 * (the AtomicTransactionTest StubConnection pattern, with call-order
 * scripting).
 */
final class CommitScriptConnection extends \CodeIgniter\Database\SQLite3\Connection
{
    public int $commits = 0;

    public function __construct(
        private readonly bool $beginResult = true,
        private readonly array $commitScript = [],
    ) {
        parent::__construct([
            'database' => 'file::memory:?cache=shared',
            'DBDriver' => 'SQLite3',
            'DBPrefix' => 'db_',
        ]);
    }

    public static function make(bool $beginResult = true, array $commitScript = []): self
    {
        return new self($beginResult, $commitScript);
    }

    public function transBegin(bool $testMode = false): bool
    {
        return $this->beginResult;
    }

    public function transCommit(): bool
    {
        $index = $this->commits++;
        $step  = $this->commitScript[$index] ?? true;

        if ($step instanceof \Throwable) {
            throw $step;
        }

        return (bool) $step;
    }

    public function transRollback(): bool
    {
        return true;
    }

    public function transStatus(): bool
    {
        return true;
    }
}
