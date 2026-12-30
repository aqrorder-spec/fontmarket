<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\RetryRefundOperation;
use Modules\Payment\Domain\Contracts\PaymentGatewayInterface;
use Modules\Payment\Domain\Contracts\PaymentTransactionRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRecoveryCaseRepositoryInterface;
use Modules\Payment\Domain\Contracts\RefundRepositoryInterface;
use Modules\Payment\Application\Commands\FinalizeRefundOperation;
use Modules\Payment\Domain\Services\RefundRetryPolicy;
use RuntimeException;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryRefundRepository;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * PM6-REM-01 (PM-AUD-06 finding PM6-PAY-02, 2026-12-30): the retry
 * surface — `spark payment:retry-refund <refundRef>` — carried no actor
 * parameter at all (the audit's reflection probe: the parameter list was
 * exactly ['string $refundRef']). The F06-REM gated the manual-resolution
 * sibling only; the retry CLI mutation surface had no operator
 * accountability.
 *
 * This lane family drives the same recipe on the retry lane: an
 * operator-id argument is resolved against the real RBAC directory and
 * must hold finance.refunds.process; the SYSTEM arm (operator id 0 — the
 * scheduled/internal recovery lanes: ProcessRefund, ReconcileRefunds,
 * the settle_child workers, where no operator exists) stays explicit and
 * documented, and never touches the gate.
 *
 * @covers PM6-PAY-02
 */
final class RetryRefundOperatorGateTest extends TestCase
{
    private const AUTHORIZED   = 601;
    private const UNPRIVILEGED = 602;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->audit = new SpyAuditWriter();
        $this->stagePrincipal(self::AUTHORIZED, 'finance');
        $this->stagePrincipal(self::UNPRIVILEGED, null);
    }

    public function testAnUnknownOperatorIsRefusedFailClosedWithAnAuditedRefusal(): void
    {
        $command = $this->command();

        try {
            $command->handle('RF-PM6-GATE-UNKNOWN', 999999);
            self::fail('An operator id with no principal must be refused before any refund work.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('not an authorized principal', $failure->getMessage());
        }

        self::assertContains('payment.retry_refund_refused_unauthorized', $this->audit->actions());
    }

    public function testAKnownButUnprivilegedOperatorIsRefusedFailClosed(): void
    {
        $command = $this->command();

        try {
            $command->handle('RF-PM6-GATE-UNPRIV', self::UNPRIVILEGED);
            self::fail('A principal without finance.refunds.process must be refused before any refund work.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('not an authorized principal', $failure->getMessage());
        }

        self::assertContains('payment.retry_refund_refused_unauthorized', $this->audit->actions());
    }

    public function testTheSystemArmProceedsPastTheGateAndNeverRefuses(): void
    {
        $command = $this->command();

        // operator id 0 = the SYSTEM arm (the scheduled/internal recovery
        // lanes): the gate never applies; the command proceeds to its typed
        // business outcome (here the unknown-reference refusal — a
        // business outcome, never an authorization refusal).
        $outcome = $command->handle('RF-PM6-SYSTEM-ARM', 0);

        self::assertSame('refused', $outcome->outcome, 'The unknown-reference BUSINESS refusal — never an authorization refusal.');
        self::assertNotContains('payment.retry_refund_refused_unauthorized', $this->audit->actions(), 'The system arm never answers an authorization refusal.');
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    private function command(): RetryRefundOperation
    {
        // The RetryRefundOperationTest construction pattern (the real
        // FinalizeRefundOperation graph over the InMemory doubles — the
        // gate refuses BEFORE any refund work, so the graph stays inert).
        $transactions   = new \Tests\Support\Payment\InMemoryPaymentTransactionRepository();
        $refunds        = new InMemoryRefundRepository();
        $recoveryCases  = new \Tests\Support\Payment\InMemoryRefundRecoveryCaseRepository();

        return new RetryRefundOperation(
            new \Tests\Support\Payment\ScriptedStatusGateway('paypal'),
            $transactions,
            $refunds,
            new \Modules\Payment\Application\Commands\FinalizeRefundOperation(
                $transactions,
                new \Tests\Support\Payment\InMemoryPaymentWebhookEventRepository(),
                $refunds,
                $recoveryCases,
                new \Tests\Support\Payment\SpyOrderStatusMutation(),
                new \Tests\Support\Payment\SpyOutbox(),
                $this->audit,
                new FixedClock('2026-12-30 09:00:00'),
            ),
            $recoveryCases,
            \Modules\Payment\Domain\Services\RefundRetryPolicy::forProvider('paypal'),
            $this->audit,
            new FixedClock('2026-12-30 09:00:00'),
        );
    }

    private function stagePrincipal(int $id, ?string $group): void
    {
        if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert([
                'id'         => $id,
                'username'   => 'retry_gate_op_' . $id,
                'status'     => 'active',
                'active'     => 1,
                'created_at' => '2026-12-30 08:00:00',
                'updated_at' => '2026-12-30 08:00:00',
            ]);
        }

        if ($group !== null
            && db()->table('auth_groups_users')->select('id')->where('user_id', $id)->where('group', $group)->limit(1)->get()->getRowArray() === null) {
            db()->table('auth_groups_users')->insert([
                'user_id'    => $id,
                'group'      => $group,
                'created_at' => '2026-12-30 08:00:00',
            ]);
        }
    }
}
