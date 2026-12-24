<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Payment;

use CodeIgniter\Database\Exceptions\DatabaseException;
use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Payment\Domain\Entities\PaymentAttempt;
use Modules\Payment\Domain\Entities\PaymentTransaction;
use Modules\Payment\Domain\Entities\PaymentWebhookEvent;
use Modules\Payment\Domain\Entities\Refund;
use Modules\Payment\Domain\Enums\PaymentAttemptStatus;
use Modules\Payment\Domain\Enums\PaymentTransactionStatus;
use Modules\Payment\Domain\Enums\RefundStatus;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentAttemptRepository;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentTransactionRepository;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentWebhookEventRepository;
use Modules\Payment\Infrastructure\Repositories\DatabaseRefundRepository;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\PaymentTestDatabase;
use Tests\Support\TestCase;

/**
 * Payment persistence over the SQLite tests lane (PAY-001..PAY-007):
 * the 2026-12-18-0800 migration staged with its Order FK parents; the
 * four repository implementations hydrate/round-trip the entities; the
 * idempotency UNIQUE constraints (idempotency_key, provider_event_id)
 * physically reject duplicates; status updates touch ONLY the status
 * columns.
 *
 * @covers PAY-001 PAY-002 PAY-003 PAY-004 PAY-005 PAY-007
 */
final class PaymentTablesMigrationTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * Staging is explicit (PaymentTestDatabase mirrors the production
     * migration order: users -> license -> catalog -> options -> assets
     * -> order tables -> payment tables), so the trait's own migration
     * runner stays off.
     */
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private const BUYER = 7;

    private DatabasePaymentAttemptRepository $attempts;

    private DatabasePaymentTransactionRepository $transactions;

    private DatabasePaymentWebhookEventRepository $webhookEvents;

    private DatabaseRefundRepository $refunds;

    private int $orderId;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentTestDatabase::stageAll([self::BUYER]);

        $this->orderId = PaymentTestDatabase::order(self::BUYER, 'FM-PayIntegration0000001', [
            'subtotal_minor' => 4500,
            'total_minor'    => 4500,
        ]);

        $this->attempts     = new DatabasePaymentAttemptRepository(
            new \Modules\Payment\Infrastructure\Models\PaymentAttemptModel(),
        );
        $this->transactions = new DatabasePaymentTransactionRepository(
            new \Modules\Payment\Infrastructure\Models\PaymentTransactionModel(),
            new FixedClock(),
        );
        $this->webhookEvents = new DatabasePaymentWebhookEventRepository(
            new \Modules\Payment\Infrastructure\Models\PaymentWebhookEventModel(),
            new FixedClock(),
        );
        $this->refunds      = new DatabaseRefundRepository(
            new \Modules\Payment\Infrastructure\Models\RefundModel(),
        );
    }

    protected function tearDown(): void
    {
        PaymentTestDatabase::regressAll();

        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // Schema (0800)
    // ----------------------------------------------------------------

    public function testTheFourPaymentTablesExistWithTheirKeyColumns(): void
    {
        $expected = [
            'payment_attempts'      => ['id', 'attempt_ref', 'order_id', 'provider', 'amount_minor', 'currency', 'status', 'redirect_url', 'return_url', 'cancel_url', 'idempotency_key', 'created_at', 'updated_at', 'expires_at'],
            'payment_transactions' => ['id', 'attempt_id', 'provider', 'provider_txn_id', 'provider_event_id', 'order_id', 'amount_minor', 'currency', 'status', 'verified_at', 'created_at'],
            'payment_webhook_events' => ['id', 'provider', 'provider_event_id', 'event_type', 'payload_redacted', 'signature_valid', 'received_at', 'processed_at'],
            'refunds'              => ['id', 'refund_ref', 'payment_transaction_id', 'order_id', 'amount_minor', 'currency', 'reason', 'status', 'provider_refund_id', 'actor_id', 'created_at', 'updated_at', 'processed_at', 'first_provider_request_at', 'retry_attempts', 'last_attempt_at', 'retry_lease_token', 'retry_lease_expires_at'],
            'refund_recovery_cases' => ['id', 'refund_id', 'refund_ref', 'payment_transaction_id', 'order_id', 'provider', 'provider_capture_id', 'amount_minor', 'currency', 'reason_code', 'status', 'resolution', 'evidence_ref', 'resolved_by', 'created_at', 'updated_at', 'resolved_at'],
        ];

        foreach ($expected as $table => $columns) {
            $this->assertTrue(\Tests\Support\Table::exists($table), $table . ' must be staged by the Payment migrations.');

            $names = array_column(db()->getFieldData($table), 'name');

            foreach ($columns as $column) {
                $this->assertContains($column, $names, sprintf('%s.%s must exist.', $table, $column));
            }
        }
    }

    // ----------------------------------------------------------------
    // Attempts (PAY-001/PAY-002)
    // ----------------------------------------------------------------

    public function testAttemptInsertAndRoundTrip(): void
    {
        $attempt = PaymentAttempt::initiate(
            attemptRef: 'PA-' . self::opaque('attempt-row-1'),
            orderId: $this->orderId,
            provider: 'fake',
            amountMinor: 4500,
            currency: 'USD',
            redirectUrl: '/webhooks/fake/pay-sandbox?ref=fakesn-1',
            returnUrl: '/account/orders',
            cancelUrl: null,
            idempotencyKey: 'pay-int-key-1',
            expiresAt: '2026-12-19 12:00:00',
        );

        $attemptId = $this->attempts->insert($attempt);

        $stored = $this->attempts->find($attemptId);

        $this->assertNotNull($stored);
        $this->assertSame($attempt->attemptRef, $stored->attemptRef);
        $this->assertSame($this->orderId, $stored->orderId);
        $this->assertSame('fake', $stored->provider);
        $this->assertSame(4500, $stored->amountMinor);
        $this->assertSame('USD', $stored->currency);
        $this->assertSame('initiated', $stored->statusValue());
        $this->assertSame('2026-12-19 12:00:00', $stored->expiresAt);

        $this->assertSame($attemptId, $this->attempts->findByIdempotencyKey('pay-int-key-1')->id);
        $this->assertSame($attemptId, $this->attempts->findByReference($attempt->attemptRef)->id);
        $this->assertSame($attemptId, $this->attempts->latestForOrder($this->orderId)->id);
    }

    public function testAttemptIdempotencyKeyIsPhysicallyUnique(): void
    {
        $first = PaymentAttempt::initiate(
            'PA-' . self::opaque('attempt-row-2'), $this->orderId, 'fake', 4500, 'USD',
            '/webhooks/fake/pay-sandbox?ref=fakesn-2', '/account/orders', null, 'pay-int-key-dup', null,
        );
        $second = PaymentAttempt::initiate(
            'PA-' . self::opaque('attempt-row-3'), $this->orderId, 'fake', 4500, 'USD',
            '/webhooks/fake/pay-sandbox?ref=fakesn-3', '/account/orders', null, 'pay-int-key-dup', null,
        );

        $this->attempts->insert($first);

        $violated = false;

        try {
            $this->attempts->insert($second);
        } catch (DatabaseException) {
            $violated = true;
        }

        $this->assertTrue(
            $violated,
            'A second attempt under the same idempotency key must be rejected by the UNIQUE constraint.',
        );
    }

    public function testAttemptUpdateStatusTouchesOnlyTheStatusColumn(): void
    {
        $attemptId = PaymentTestDatabase::attempt($this->orderId, 'pay-int-status-1');

        $before = $this->attemptRow($attemptId);

        $this->attempts->updateStatus($attemptId, PaymentAttemptStatus::SUCCEEDED);

        $after = $this->attemptRow($attemptId);

        $this->assertSame('succeeded', $after['status']);
        $this->assertSame($before['attempt_ref'], $after['attempt_ref']);
        $this->assertSame($before['order_id'], $after['order_id']);
        $this->assertSame($before['provider'], $after['provider']);
        $this->assertSame($before['amount_minor'], $after['amount_minor']);
        $this->assertSame($before['currency'], $after['currency']);
        $this->assertSame($before['idempotency_key'], $after['idempotency_key']);
        $this->assertSame($before['expires_at'], $after['expires_at']);
    }

    // ----------------------------------------------------------------
    // Transactions (PAY-003/PAY-004)
    // ----------------------------------------------------------------

    public function testTransactionInsertVerifyAndLookups(): void
    {
        $attemptId = PaymentTestDatabase::attempt($this->orderId, 'pay-int-txn-1');

        $transactionId = $this->transactions->insert(PaymentTransaction::recordPending(
            attemptId: $attemptId,
            provider: 'fake',
            providerTxnId: null,
            orderId: $this->orderId,
            amountMinor: 4500,
            currency: 'USD',
        ));

        $this->transactions->markVerified($transactionId, 'ftxn-int-1', '2026-12-18 12:05:00');

        $stored = $this->transactions->find($transactionId);

        $this->assertSame('verified', $stored->statusValue());
        $this->assertSame('ftxn-int-1', $stored->providerTxnId);
        $this->assertSame('2026-12-18 12:05:00', $stored->verifiedAt);

        $this->assertSame($transactionId, $this->transactions->findByProviderTxnId('fake', 'ftxn-int-1')->id);
        $this->assertSame($transactionId, $this->transactions->findForAttempt($attemptId)->id);
        $this->assertSame($transactionId, $this->transactions->findVerifiedForOrder($this->orderId)->id);
        $this->assertSame($transactionId, $this->transactions->findVerifiedForAttempt($attemptId)->id);
    }

    public function testTransactionMarkFailed(): void
    {
        $attemptId    = PaymentTestDatabase::attempt($this->orderId, 'pay-int-txn-2');
        $transactionId = $this->transactions->insert(PaymentTransaction::recordPending(
            $attemptId, 'fake', null, $this->orderId, 4500, 'USD',
        ));

        $this->transactions->markFailed($transactionId);

        $this->assertSame(
            PaymentTransactionStatus::FAILED,
            $this->transactions->find($transactionId)->status,
        );
    }

    // ----------------------------------------------------------------
    // Webhook events (PAY-003/PAY-004/PAY-005) — the physical anchor
    // ----------------------------------------------------------------

    public function testProviderEventIdIsPhysicallyUnique(): void
    {
        $this->webhookEvents->insert(PaymentWebhookEvent::received(
            'fake', 'evt-int-dup-1', 'payment_succeeded', '{"event_kind":"payment_succeeded"}', true, '2026-12-18 12:05:00',
        ));

        try {
            $this->webhookEvents->insert(PaymentWebhookEvent::received(
                'fake', 'evt-int-dup-1', 'payment_succeeded', '{"event_kind":"payment_succeeded"}', true, '2026-12-18 12:06:00',
            ));
            $this->fail('A re-delivered provider event id must be rejected by the UNIQUE provider_event_id constraint (PAY-004).');
        } catch (DatabaseException) {
            // expected: the idempotency anchor is physical.
        }

        $existing = $this->webhookEvents->findByProviderEventId('fake', 'evt-int-dup-1');

        $this->assertNotNull($existing, 'The duplicate resolves to the existing row instead.');
    }

    public function testWebhookMarkProcessedAndInvalidSignatureRecord(): void
    {
        $eventId = $this->webhookEvents->insert(PaymentWebhookEvent::received(
            'fake', 'evt-int-2', 'payment_succeeded', '{"event_kind":"payment_succeeded"}', true, '2026-12-18 12:05:00',
        ));

        $this->webhookEvents->markProcessed($eventId, '2026-12-18 12:05:01');

        $stored = $this->webhookEvents->find($eventId);

        $this->assertSame('2026-12-18 12:05:01', $stored->processedAt);

        $rejectedId = $this->webhookEvents->insert(PaymentWebhookEvent::received(
            'fake', 'rejected-000000000000000001', 'signature_invalid', '{"redacted":"unparsed"}', false, '2026-12-18 12:07:00',
        ));

        $rejected = $this->webhookEvents->find($rejectedId);

        $this->assertFalse($rejected->signatureValid);
        $this->assertNull($rejected->processedAt, 'Rejected-signature rows are never processed.');
    }

    // ----------------------------------------------------------------
    // Refunds (PAY-007)
    // ----------------------------------------------------------------

    public function testRefundInsertStatusAndSeparationFromTheTransaction(): void
    {
        $attemptId = PaymentTestDatabase::attempt($this->orderId, 'pay-int-refund-1');
        $transactionId = PaymentTestDatabase::transaction($attemptId, $this->orderId);

        $refund = Refund::request(
            refundRef: 'RF-' . self::opaque('refund-row-1'),
            paymentTransactionId: $transactionId,
            orderId: $this->orderId,
            amountMinor: 1000,
            currency: 'USD',
            provider: 'fake',
            reason: 'integration refund',
            actorId: self::BUYER,
            firstProviderRequestAt: '2026-12-24 12:00:00',
        );

        $refundId = $this->refunds->insert($refund);

        $this->refunds->updateStatus($refundId, RefundStatus::PROCESSED, 'RFK-1', '2026-12-18 12:10:00');

        $stored = $this->refunds->find($refundId);

        $this->assertSame('processed', $stored->statusValue());
        $this->assertSame('RFK-1', $stored->providerRefundId);
        $this->assertSame('2026-12-18 12:10:00', $stored->processedAt);
        $this->assertSame(self::BUYER, $stored->actorId);
        $this->assertSame('2026-12-24 12:00:00', $stored->firstProviderRequestAt);
        $this->assertSame(1, $stored->retryAttempts);

        // The original transaction row stands untouched (PAY-007).
        $transactionRow = $this->transactionRow($transactionId);

        $this->assertSame('verified', $transactionRow['status']);
        $this->assertSame(4500, (int) $transactionRow['amount_minor']);
    }

    // ----------------------------------------------------------------
    // Refund retry/recovery metadata (P1-RF-02 follow-up)
    // ----------------------------------------------------------------

    public function testRefundRetryMetadataLeaseLifecycleAndReconciliationSeams(): void
    {
        $attemptId = PaymentTestDatabase::attempt($this->orderId, 'pay-int-retry-1');
        $transactionId = PaymentTestDatabase::transaction($attemptId, $this->orderId);
        $refundId = PaymentTestDatabase::refund($transactionId, $this->orderId, [
            'refund_ref' => 'RF-' . self::opaque('retry-row-1'),
            'first_provider_request_at' => '2026-12-24 10:00:00',
            'retry_attempts' => 1,
            'last_attempt_at' => '2026-12-24 10:00:00',
        ]);

        // claim a lease
        $this->refunds->updateRetryMetadata(
            $refundId,
            '2026-12-24 10:00:00',
            2,
            '2026-12-24 11:00:00',
            'lease-token-1',
            '2026-12-24 11:15:00',
        );

        $locked = $this->refunds->lockByReference('RF-' . self::opaque('retry-row-1'));

        $this->assertNotNull($locked);
        $this->assertSame('lease-token-1', $locked->retryLeaseToken);
        $this->assertSame(2, $locked->retryAttempts);
        // write-once anchor never moves on retry
        $this->assertSame('2026-12-24 10:00:00', $locked->firstProviderRequestAt);

        // unresolved-status movement anchoring (no status transition)
        $this->refunds->recordProviderRefundId($refundId, 'RFK-UNRESOLVED-1');

        $anchored = $this->refunds->find($refundId);
        $this->assertSame('RFK-UNRESOLVED-1', $anchored->providerRefundId);
        $this->assertSame('requested', $anchored->statusValue(), 'Anchoring a movement id never transitions status.');

        // clear the lease
        $this->refunds->updateRetryMetadata(
            $refundId,
            '2026-12-24 10:00:00',
            2,
            '2026-12-24 11:00:00',
            null,
            null,
        );

        $cleared = $this->refunds->find($refundId);
        $this->assertNull($cleared->retryLeaseToken);
        $this->assertNull($cleared->retryLeaseExpiresAt);

        // reconciliation scan: the open reservation is visible
        $open = $this->refunds->listOpenForReconciliation(10);
        $this->assertContains($refundId, array_map(static fn (Refund $r): int => (int) $r->id, $open));
    }

    public function testRecoveryCaseInsertLookupAndOneWayResolution(): void
    {
        $attemptId = PaymentTestDatabase::attempt($this->orderId, 'pay-int-recovery-1');
        $transactionId = PaymentTestDatabase::transaction($attemptId, $this->orderId);
        $refundRef = 'RF-' . self::opaque('recovery-row-1');
        $refundId = PaymentTestDatabase::refund($transactionId, $this->orderId, [
            'refund_ref' => $refundRef,
        ]);

        $cases = new \Modules\Payment\Infrastructure\Repositories\DatabaseRefundRecoveryCaseRepository(
            new \Modules\Payment\Infrastructure\Models\RefundRecoveryCaseModel(),
        );

        $case = \Modules\Payment\Domain\Entities\RefundRecoveryCase::open(
            refundId: $refundId,
            refundRef: $refundRef,
            paymentTransactionId: $transactionId,
            orderId: $this->orderId,
            provider: 'fake',
            providerCaptureId: 'ftxn-recovery-1',
            amountMinor: 1000,
            currency: 'USD',
            reasonCode: \Modules\Payment\Domain\Entities\RefundRecoveryCase::REASON_RETENTION_EXPIRED_UNKNOWN_MOVEMENT,
        );

        $caseId = $cases->insert($case);

        $found = $cases->findForRefund($refundId);
        $this->assertNotNull($found);
        $this->assertSame($refundRef, $found->refundRef);
        $this->assertSame('open', $found->status);
        $this->assertTrue($found->isOpen());

        $list = $cases->listOpen(10);
        $this->assertContains($caseId, array_map(static fn ($c): int => (int) $c->id, $list));

        // P2-RR-10: the unconditional resolve() was removed — resolution
        // is ONLY the conditional compare-and-set. The first committed
        // decision resolves the OPEN row.
        $resolutionOutcome = $cases->resolveIfOpen($caseId, 'rejected', self::BUYER, 'evidence://provider-history-1', '2026-12-24 12:30:00');

        $this->assertSame('resolved', $resolutionOutcome, 'The CAS resolves the open case on its first committed decision.');

        $resolved = $cases->find($caseId);
        $this->assertSame('resolved', $resolved->status);
        $this->assertSame('rejected', $resolved->resolution);
        $this->assertSame(self::BUYER, $resolved->resolvedBy);
        $this->assertSame('evidence://provider-history-1', $resolved->evidenceRef);
        $this->assertSame('2026-12-24 12:30:00', $resolved->resolvedAt);
        $this->assertSame([], $cases->listOpen(10), 'A resolved case leaves the open worklist.');
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    /**
     * Deterministic 22-char base62 ref tail (md5 hex is a base62 subset).
     */
    private static function opaque(string $seed): string
    {
        return str_pad(substr(md5($seed), 0, 22), 22, '0');
    }

    /**
     * @return array<string, string|null>
     */
    private function attemptRow(int $attemptId): array
    {
        return db()->table('payment_attempts')
            ->select('attempt_ref, order_id, provider, amount_minor, currency, status, idempotency_key, expires_at')
            ->where('id', $attemptId)
            ->limit(1)
            ->get()
            ->getRowArray();
    }

    /**
     * @return array<string, string|null>
     */
    private function transactionRow(int $transactionId): array
    {
        return db()->table('payment_transactions')
            ->select('status, amount_minor, provider_txn_id, verified_at')
            ->where('id', $transactionId)
            ->limit(1)
            ->get()
            ->getRowArray();
    }

    // ----------------------------------------------------------------
    // Refund provider namespacing (PAY-002, wave 3)
    // ----------------------------------------------------------------

    public function testRefundProviderRefundIdIsPhysicallyUniquePerProvider(): void
    {
        $attemptId = PaymentTestDatabase::attempt($this->orderId, 'pay-int-refund-uq');
        $transactionId = PaymentTestDatabase::transaction($attemptId, $this->orderId);

        $first = PaymentTestDatabase::refund($transactionId, $this->orderId, [
            'provider'             => 'fake',
            'provider_refund_id'  => 'RFK-SAME-REFUND-1',
        ]);

        $this->assertGreaterThan(0, $first);

        // The composite UNIQUE (provider, provider_refund_id): a second
        // refund row under the same provider + provider refund id is a
        // physical double-refund — rejected by the schema (the
        // duplicate-refund-webhook race backstop, PAY-006's physical twin).
        try {
            PaymentTestDatabase::refund($transactionId, $this->orderId, [
                'provider'             => 'fake',
                'provider_refund_id'  => 'RFK-SAME-REFUND-1',
            ]);

            $this->fail('A duplicate (provider, provider_refund_id) refund must be rejected physically.');
        } catch (DatabaseException) {
            // expected: the unique constraint surfaced as a database
            // exception on the test lane (transException semantics)
        }

        // A DIFFERENT provider may legitimately reuse the refund id —
        // provider ids are namespaced, never global (ADR-0028 pattern).
        $crossProvider = PaymentTestDatabase::refund($transactionId, $this->orderId, [
            'provider'             => 'paypal',
            'provider_refund_id'  => 'RFK-SAME-REFUND-1',
        ]);

        $this->assertGreaterThan(0, $crossProvider);
    }

    public function testRefundedTotalCountsOnlyNonRejectedRefunds(): void
    {
        $attemptId = PaymentTestDatabase::attempt($this->orderId, 'pay-int-refund-sum');
        $transactionId = PaymentTestDatabase::transaction($attemptId, $this->orderId);

        PaymentTestDatabase::refund($transactionId, $this->orderId, [
            'provider'     => 'fake',
            'amount_minor' => 1500,
            'status'       => 'processed',
        ]);
        PaymentTestDatabase::refund($transactionId, $this->orderId, [
            'provider'     => 'fake',
            'amount_minor' => 500,
            'status'       => 'approved',
        ]);
        PaymentTestDatabase::refund($transactionId, $this->orderId, [
            'provider'     => 'fake',
            'amount_minor' => 900,
            'status'       => 'rejected',
        ]);

        $repository = new DatabaseRefundRepository(model(\Modules\Payment\Infrastructure\Models\RefundModel::class));

        // Reservation model: requested/approved/processed reserve the
        // money; a rejection releases its slice.
        $this->assertSame(2000, $repository->refundedTotalMinorFor($transactionId));
    }
}
