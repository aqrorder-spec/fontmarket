<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Payment;

use Modules\Payment\Application\Commands\ResolveLateRecovery;
use Modules\Payment\Domain\Entities\PaymentLateRecovery;
use RuntimeException;
use Tests\Support\Payment\FixedClock;
use Tests\Support\Payment\InMemoryPaymentLateRecoveryRepository;
use Tests\Support\Payment\SpyAuditWriter;
use Tests\Support\TestCase;

/**
 * PM6-REM-01 (PM-AUD-06 finding PM6-PAY-01, 2026-12-30): the
 * late-recovery resolution lane — `spark payment:late-recovery <id>
 * --note "..." --by <adminUserId>` — carried NO operator authorization
 * gate (the F06 class FIN-CP02 recorded as an owner-side follow-up) and
 * ZERO test lanes. The audit probe proved it: operator id 999999 (no
 * principal anywhere) resolved a case and stamped the audit row
 * verbatim.
 *
 * This lane family drives the F06-REM recipe on the surface: the
 * operator id is resolved against the REAL RBAC directory
 * (ActorContextFactory::forUserId) and must hold finance.refunds.process
 * (the 'finance' group / the admin wildcard). An unknown or
 * unprivileged operator is refused fail-closed with an AUDITED refusal
 * row and ZERO state movement; an authorized operator resolves the case
 * and the STORED row is re-read resolved (the PM6-QA-01 fixture
 * discipline — a fixture's "apply" is only proven by re-reading the
 * stored state, never the return value).
 *
 * @covers PM6-PAY-01 PM6-QA-01
 */
final class ResolveLateRecoveryTest extends TestCase
{
    private const AUTHORIZED   = 501;
    private const UNPRIVILEGED = 502;

    private InMemoryPaymentLateRecoveryRepository $cases;

    private SpyAuditWriter $audit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cases = new InMemoryPaymentLateRecoveryRepository();
        $this->audit = new SpyAuditWriter();
        $this->stageCase(88, 'TT-PM6-R1');
        $this->stagePrincipal(self::AUTHORIZED, 'finance');
        $this->stagePrincipal(self::UNPRIVILEGED, null);
    }

    public function testAnAuthorizedOperatorResolvesTheCaseAndTheStoredRowIsReReadResolved(): void
    {
        $command = new ResolveLateRecovery($this->cases, $this->audit, new FixedClock('2026-12-30 09:00:00'));

        self::assertTrue($command->resolve(1, 'refunded via provider console', self::AUTHORIZED));

        self::assertContains('payment.late_recovery_resolved', $this->audit->actions());
        self::assertSame(self::AUTHORIZED, $this->audit->records[array_key_first($this->audit->records)]['context']['resolved_by'] ?? null);

        // PM6-QA-01: re-read the STORED row — the fixture's resolve() must
        // actually apply (the audit's array-union trap answered true while
        // the row stayed open).
        $stored = $this->cases->findForAttempt(88);
        self::assertNotNull($stored);
        self::assertSame('resolved', $stored->status, 'PM6-QA-01: the stored row is resolved, not merely answered-so.');
        self::assertSame(self::AUTHORIZED, $stored->resolvedBy);
    }

    public function testAnUnknownOperatorIsRefusedFailClosedWithAnAuditedRefusal(): void
    {
        $command = new ResolveLateRecovery($this->cases, $this->audit, new FixedClock('2026-12-30 09:00:00'));

        try {
            $command->resolve(1, 'probe disposition', 999999);
            self::fail('An operator id with no principal must be refused.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('not an authorized principal', $failure->getMessage());
        }

        self::assertContains('payment.late_recovery_refused_unauthorized', $this->audit->actions());

        $stored = $this->cases->findForAttempt(88);
        self::assertNotNull($stored);
        self::assertSame('open', $stored->status, 'Zero state movement on the refusal.');
    }

    public function testAKnownButUnprivilegedOperatorIsRefusedFailClosed(): void
    {
        $command = new ResolveLateRecovery($this->cases, $this->audit, new FixedClock('2026-12-30 09:00:00'));

        try {
            $command->resolve(1, 'probe disposition', self::UNPRIVILEGED);
            self::fail('A principal without finance.refunds.process must be refused.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('not an authorized principal', $failure->getMessage());
        }

        self::assertContains('payment.late_recovery_refused_unauthorized', $this->audit->actions());

        $stored = $this->cases->findForAttempt(88);
        self::assertNotNull($stored);
        self::assertSame('open', $stored->status, 'Zero state movement on the refusal.');
    }

    public function testAnAlreadyResolvedCaseAnswersFalseForTheAuthorizedOperator(): void
    {
        $command = new ResolveLateRecovery($this->cases, $this->audit, new FixedClock('2026-12-30 09:00:00'));

        self::assertTrue($command->resolve(1, 'first disposition', self::AUTHORIZED));
        self::assertFalse($command->resolve(1, 'second disposition', self::AUTHORIZED), 'A repeated resolution never double-resolves.');
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    private function stageCase(int $attemptId, string $providerTxnId): void
    {
        $this->cases->insertIfAbsent(PaymentLateRecovery::fromRow([
            'order_id'        => 77,
            'attempt_id'      => $attemptId,
            'provider'        => 'fake',
            'provider_txn_id' => $providerTxnId,
            'amount_minor'    => 12345,
            'currency'        => 'USD',
            'status'          => 'open',
            'detected_at'     => '2026-12-30 00:00:00',
        ]));
    }

    private function stagePrincipal(int $id, ?string $group): void
    {
        if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() === null) {
            db()->table('users')->insert([
                'id'         => $id,
                'username'   => 'late_recovery_op_' . $id,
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
