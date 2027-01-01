<?php

declare(strict_types=1);

namespace Tests\Unit\Modules\Admin;

use Common\Authorization\ActorContext;
use Modules\Admin\Infrastructure\Audit\DatabaseAuditWriter;
use Tests\Support\Admin\InMemoryAuditLogRepository;
use Tests\Support\TestCase;

/**
 * PM-RIDER-03 (PM-AUD-05 §5.2/§5.7, 2027-01-01): the worker-mode
 * actor-staleness EVIDENCE lane — the audit's "worker-mode staleness of
 * the construction-time actor UNCONFIRMED (FPM deployment assumed)" is
 * now CONFIRMED by characterization.
 *
 * DatabaseAuditWriter captures the ActorContext at CONSTRUCTION (the
 * Admin\Services factory binds service('actorContext') once). Under
 * FPM every request re-builds the writer per boot, so the capture is
 * always fresh. Under a WORKER (the scheduled `php spark tasks` runner,
 * a future queue worker — ADR-0014), the writer is constructed once and
 * lives for the whole process: its stamp tracks the BOOT-time actor,
 * never the live directory. This lane stages exactly that shape — an
 * operator whose group membership is REVOKED mid-process — and records
 * what the audit row then claims:
 *
 *   OBSERVED: the row still stamps the revoked actor's id AND the
 *   revoked groups — the stale capture is what the money-moving
 *   commands' audit rows carry in worker mode (the §5.2 ProcessPayout
 *   reading: the audit actor is the writer's construction-time
 *   actorContext, not the acting identity).
 *
 * This is CHARACTERIZATION, not a fix: re-binding the writer per
 * operation (or stamping from the command's own actor parameter) is a
 * worker-auth design decision that stays owner-side, recorded OPEN.
 *
 * @covers PM5-ADM worker-mode staleness note
 */
final class WorkerActorStalenessTest extends TestCase
{
    public function testARevokedActorStillStampsItsConstructionTimeIdentity(): void
    {
        // The worker boots: the writer captures the actor with its
        // directory-fresh groups.
        $bootActor = new ActorContext(
            7,
            'worker-boot@example.test',
            ['finance'],
            ['finance.payouts.approve'],
            'worker_boot_correlation',
        );

        $repository = new InMemoryAuditLogRepository();
        $writer     = new DatabaseAuditWriter($repository, new \Tests\Support\Admin\FixedClock(), $bootActor);

        // Mid-process, the directory revokes the group (the live RBAC no
        // longer answers 'finance' for user 7 — simulated by the fresh
        // resolution the worker NEVER performs).
        $liveDirectoryNow = new ActorContext(
            7,
            'worker-boot@example.test',
            [],
            [],
            'worker_boot_correlation',
        );

        self::assertNotSame($bootActor->groups, $liveDirectoryNow->groups, 'The lane stages a real revocation: the directory and the boot capture disagree.');

        // The worker writes a privileged action's audit row through the
        // long-lived writer (the ProcessPayout shape: money moves, the
        // row's actor is the writer's capture).
        $writer->record('finance.payout_processed', 'payout_request', 99, ['amount_minor' => 250000]);

        $row = $repository->rows[0];

        self::assertSame(7, $row->actorId, 'The row stamps the boot actor id.');
        self::assertSame(['finance'], $row->actorGroups, 'OBSERVED STALENESS: the row stamps the REVOKED group — the construction-time capture, never the live directory. The fix posture stays owner-side (recorded OPEN).');
        self::assertSame('worker_boot_correlation', $row->correlationId);
    }

    public function testTheStampNeverRebindsFromTheLiveDirectory(): void
    {
        // The complementary half: two writes through the same writer,
        // the directory revoking in between — BOTH rows carry the same
        // boot capture (a per-write rebind would answer the second row
        // with the revoked shape).
        $bootActor = new ActorContext(8, 'worker-two@example.test', ['moderator'], [], 'boot_two');

        $repository = new InMemoryAuditLogRepository();
        $writer     = new DatabaseAuditWriter($repository, new \Tests\Support\Admin\FixedClock(), $bootActor);

        $writer->record('first.action', 'x', 1, []);
        $writer->record('second.action', 'x', 2, []);

        self::assertSame(['moderator'], $repository->rows[0]->actorGroups);
        self::assertSame(['moderator'], $repository->rows[1]->actorGroups, 'The capture is frozen for the writer\'s lifetime — the worker-mode staleness is structural, not incidental.');
    }
}
