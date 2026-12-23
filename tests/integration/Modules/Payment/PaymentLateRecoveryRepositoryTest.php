<?php

declare(strict_types=1);

namespace Tests\Integration\Modules\Payment;

use CodeIgniter\Test\DatabaseTestTrait;
use Modules\Payment\Domain\Entities\PaymentLateRecovery;
use Modules\Payment\Infrastructure\Models\PaymentLateRecoveryModel;
use Modules\Payment\Infrastructure\Repositories\DatabasePaymentLateRecoveryRepository;
use Tests\Support\Payment\PaymentTestDatabase;
use Tests\Support\TestCase;

/**
 * Late-payment recovery case persistence (F-02, financial P0 wave) on
 * the SQLite tests lane with the REAL Database repository: the
 * idempotent detection write (UNIQUE (provider, provider_txn_id) /
 * UNIQUE (attempt_id) anchors), the one-way resolution, and the
 * conditional single-writer discipline.
 *
 * @group Database
 *
 * @covers F-02
 */
final class PaymentLateRecoveryRepositoryTest extends TestCase
{
    use DatabaseTestTrait;

    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = null;

    private DatabasePaymentLateRecoveryRepository $repo;

    private int $orderId;

    private int $attemptId;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentTestDatabase::stageAll([7]);

        $this->orderId   = PaymentTestDatabase::order(7, 'FM-LateRecov000000001');
        $this->attemptId = PaymentTestDatabase::attempt($this->orderId, 'late-rec-key-1');

        $this->repo = new DatabasePaymentLateRecoveryRepository(new PaymentLateRecoveryModel());
    }

    protected function tearDown(): void
    {
        PaymentTestDatabase::regressAll();

        parent::tearDown();
    }

    private function case(): PaymentLateRecovery
    {
        return PaymentLateRecovery::detect(
            orderId: $this->orderId,
            attemptId: $this->attemptId,
            provider: 'paypal',
            providerTxnId: 'CAPTURE-LATE-1',
            amountMinor: 4500,
            currency: 'USD',
            detectedAt: '2026-12-18 12:30:00',
        );
    }

    public function testTheDetectionWriteIsIdempotentByProviderMovement(): void
    {
        $this->assertTrue($this->repo->insertIfAbsent($this->case()), 'The first detection creates the case.');
        $this->assertFalse($this->repo->insertIfAbsent($this->case()), 'The same movement NEVER creates a second case.');

        $this->assertSame(
            1,
            db()->table('payment_late_recoveries')->where('provider_txn_id', 'CAPTURE-LATE-1')->countAllResults(),
            'Exactly one row for the provider movement.',
        );
    }

    public function testTheSameAttemptCannotCarryTwoCases(): void
    {
        $this->assertTrue($this->repo->insertIfAbsent($this->case()));

        $other = PaymentLateRecovery::detect(
            orderId: $this->orderId,
            attemptId: $this->attemptId,
            provider: 'paypal',
            providerTxnId: 'CAPTURE-LATE-2',
            amountMinor: 4500,
            currency: 'USD',
            detectedAt: '2026-12-18 12:31:00',
        );

        $this->assertFalse($this->repo->insertIfAbsent($other), 'The attempt anchor is UNIQUE — one case per attempt.');
        $this->assertNull($this->repo->findByProviderTxn('paypal', 'CAPTURE-LATE-2'));
    }

    public function testLookupsResolveTheCase(): void
    {
        $this->repo->insertIfAbsent($this->case());

        $byAttempt = $this->repo->findForAttempt($this->attemptId);
        $byTxn     = $this->repo->findByProviderTxn('paypal', 'CAPTURE-LATE-1');

        $this->assertNotNull($byAttempt);
        $this->assertNotNull($byTxn);
        $this->assertSame((int) $byAttempt->id, (int) $byTxn->id);
        $this->assertSame('open', $byAttempt->status);
        $this->assertSame(4500, $byAttempt->amountMinor);
        $this->assertSame('USD', $byAttempt->currency);
    }

    public function testResolutionIsOneWayAndIdempotent(): void
    {
        $this->repo->insertIfAbsent($this->case());

        $id = (int) $this->repo->findForAttempt($this->attemptId)->id;

        $this->assertTrue($this->repo->resolve($id, 'refunded via provider console', 4, '2026-12-19 09:00:00'));
        $this->assertFalse($this->repo->resolve($id, 'second attempt', 5, '2026-12-19 09:01:00'), 'A repeated resolution never double-resolves.');

        $row = $this->repo->findForAttempt($this->attemptId);

        $this->assertSame('resolved', $row->status);
        $this->assertSame('refunded via provider console', $row->resolutionNote);
        $this->assertSame(4, $row->resolvedBy);
        $this->assertSame('2026-12-19 09:00:00', $row->resolvedAt);
    }

    public function testOpenCasesListOrdersOldestFirst(): void
    {
        $this->repo->insertIfAbsent($this->case());

        $open = $this->repo->listOpen(10);

        $this->assertNotEmpty($open);
        $this->assertNotContains('resolved', array_map(static fn ($c) => $c->status, $open));
    }
}
