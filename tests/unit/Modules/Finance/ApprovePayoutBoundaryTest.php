<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Finance;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Modules\Finance\Application\Commands\ApprovePayout;
use Modules\Finance\Infrastructure\Models\PayoutRequestModel;
use Modules\Finance\Infrastructure\Repositories\DatabasePayoutRequestRepository;
use RuntimeException;
use Tests\Support\Finance\FixedClock;
use Tests\Support\TestCase;

/**
 * PM5-REM-02 (PM-AUD-05 PM5-ADM-01): ApprovePayout commits the payout's
 * conditional status write and its audit row in ONE AtomicTransaction
 * boundary — a FAILING audit write rolls the approval back (before the
 * fix the CAS write committed FIRST and the audit row appended after: an
 * audit failure left an approved, unaudited payout). Runs on the REAL
 * repository over the shared tests database so the rollback is physical.
 *
 * @covers PM5-ADM-01
 */
final class ApprovePayoutBoundaryTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Finance';

    private const APPROVER = 5;

    protected function setUp(): void
    {
        parent::setUp();
    }

    public function testAFailedAuditRowRollsTheApprovalBack(): void
    {
        $requestId = $this->stageRequestedPayout();

        $approve = new ApprovePayout(
            $this->payoutRequests(),
            new ThrowingAuditWriter(),
            new FixedClock('2026-12-29 12:00:00'),
        );

        try {
            $approve->handle($this->approver(), $requestId);
            self::fail('The failing audit write must roll the approval back.');
        } catch (RuntimeException $failure) {
            self::assertSame('audit_logs insert failed (boundary lane)', $failure->getMessage());
        }

        $row = db()->table('payout_requests')->select('status, approved_by')->where('id', $requestId)->get()->getRowArray();

        self::assertNotNull($row);
        self::assertSame('requested', $row['status'], 'PM5-ADM-01: the payout stays requested when its audit row cannot land.');
        self::assertNull($row['approved_by']);
    }

    // ----------------------------------------------------------------
    // Fixtures
    // ----------------------------------------------------------------

    private function payoutRequests(): DatabasePayoutRequestRepository
    {
        return new DatabasePayoutRequestRepository(
            model(PayoutRequestModel::class),
            new FixedClock('2026-12-29 12:00:00'),
        );
    }

    private function stageUserIfMissing(int $id, string $username): void
    {
        if (db()->table('users')->select('id')->where('id', $id)->limit(1)->get()->getRowArray() !== null) {
            return;
        }

        db()->table('users')->insert([
            'id'         => $id,
            'username'   => $username,
            'created_at' => '2026-12-29 12:00:00',
            'updated_at' => '2026-12-29 12:00:00',
        ]);
    }

    private function stageRequestedPayout(): int
    {
        // payout_requests carries FKs to users (creator/requested/approved)
        // — the creator row AND the approver row must exist (the CAS stamps
        // approved_by). Idempotent staging: another lane in the same process
        // may already have landed the row (PM4 lesson-5 pattern).
        $this->stageUserIfMissing(42, 'payout-approver-fixture');
        $this->stageUserIfMissing(self::APPROVER, 'payout-boundary-approver');

        db()->table('payout_requests')->insert([
            'payout_ref'   => 'PR-PM5-BND-' . substr(bin2hex(random_bytes(4)), 0, 8),
            'creator_id'   => 42,
            'amount_minor' => 250000,
            'currency'     => 'USD',
            'status'       => 'requested',
            'requested_by' => 42,
            'reason'       => 'boundary lane',
            'created_at'   => '2026-12-29 12:00:00',
            'updated_at'   => '2026-12-29 12:00:00',
        ]);

        return (int) db()->insertID();
    }

    private function approver(): ActorContext
    {
        return new ActorContext(
            self::APPROVER,
            'approver@example.test',
            ['finance'],
            [Permissions::FINANCE_PAYOUTS_APPROVE],
            'req_payout_boundary',
        );
    }
}

final class ThrowingAuditWriter implements AuditWriterInterface
{
    public function record(string $action, string $targetType, int|string|null $targetId, array $context = []): void
    {
        throw new RuntimeException('audit_logs insert failed (boundary lane)');
    }
}
