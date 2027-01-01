<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Creator;

use Common\Authorization\Permissions;
use Modules\Creator\Application\SubmitApplication;
use Modules\Creator\Config\Services as CreatorServices;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Infrastructure\Repositories\CreatorApplicationRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;

/**
 * PM5-REM-01 (PM-AUD-05 finding PM5-IDN-01, 2026-12-29): the `creator` group
 * is part of the approval. The grant used to ride an outbox subscriber that
 * swallowed failure while the processor marked the row processed — approved
 * without the group, never retried (PROVEN at the audit). The grant now
 * belongs to the decision's OWN transaction: it lands with the approval, and
 * a failing grant fails the decision (the row, the profile link, the event
 * and the audit row all stay put).
 *
 * The grant writes Shield's `auth_groups_users`, so the lanes run on the
 * shared migrated schema with REAL Shield users.
 *
 * @covers PM5-IDN-01
 */
final class CreatorApprovalGroupGrantTest extends TestCase
{
    protected $migrate     = false;
    protected $migrateOnce = false;
    protected $refresh     = false;
    protected $namespace   = 'Modules\Creator';

    protected function setUp(): void
    {
        parent::setUp();

        // The production wiring under test (Creator\Config\Services::
        // decideApplication) resolves service('outbox') through the kernel's
        // registrar chain, which fires at pre_system in the web entry only —
        // a phpunit process that ran no feature request must register it
        // explicitly (the same call the MySQL child workers make at boot).
        \Config\Services::registerModules();
    }

    public function testApprovingAnApplicationGrantsTheCreatorGroupInTheSameTransaction(): void
    {
        [$applicationId, $applicantId, $decider] = $this->stageUnderReview();

        CreatorServices::decideApplication()->handle($decider, $applicationId, ApplicationStatus::APPROVED, 'welcome');

        self::assertSame(1, $this->groupRows($applicantId), 'The approved applicant holds the creator group.');
        self::assertSame(
            1,
            db()->table('audit_logs')->where('action', 'identity.group_granted')->where('target_id', (string) $applicantId)->countAllResults(),
            'The privilege change is audited with the decision.',
        );
    }

    public function testAFailingGroupGrantFailsTheDecisionAndMovesNothing(): void
    {
        [$applicationId, $applicantId, $decider] = $this->stageUnderReview();

        // The grant's INSERT fails for the decision's whole duration.
        $groups = db()->prefixTable('auth_groups_users'); // the tests group runs under DBPrefix 'db_'
        db()->query("CREATE TRIGGER pm5_block_group BEFORE INSERT ON {$groups} BEGIN SELECT RAISE(ABORT, 'pm5: groups table unavailable'); END");

        try {
            CreatorServices::decideApplication()->handle($decider, $applicationId, ApplicationStatus::APPROVED, 'welcome');

            self::fail('A decision whose privilege grant fails must not commit.');
        } catch (\RuntimeException $failure) {
            // TransactionFailure (the production posture: the poisoned boundary
            // refuses to commit) or the grant's own refusal (exception posture).
            self::assertSame('under_review', $this->applicationStatus($applicationId), 'The application stays undecided.');
            self::assertSame(0, db()->table('creator_profiles')->where('user_id', $applicantId)->countAllResults(), 'No profile link row.');
            self::assertSame(0, db()->table('outbox_events')->where('event_name', 'creator.application_approved')->where('aggregate_id', (string) $applicationId)->countAllResults(), 'No approved event for THIS application.');
            self::assertSame(0, db()->table('audit_logs')->where('action', 'creator.application_decided')->where('target_id', (string) $applicationId)->like('context', '"to":"approved"')->countAllResults(), 'No approval audit row for THIS application.');
            self::assertSame(0, $this->groupRows($applicantId));
        } finally {
            db()->query('DROP TRIGGER IF EXISTS pm5_block_group');
        }
    }

    /**
     * @return array{0: int, 1: int, 2: \Common\Authorization\ActorContext}
     */
    private function stageUnderReview(): array
    {
        $applicantId = $this->shieldUser('pm5-applicant');
        $moderatorId = $this->shieldUser('pm5-moderator');

        $applications = new CreatorApplicationRepository(new FixedClock());
        $clock        = new FixedClock();

        $application = (new SubmitApplication($applications, new SpyOutbox(), new SpyAuditWriter(), $clock, service('capabilityGuard')))
            ->handle($this->actorContext($applicantId, ['buyer'], []), 'Ghost Foundry');

        $applicationId = (int) $application->id;
        $decider       = $this->actorContext($moderatorId, ['moderator'], [Permissions::CREATOR_APPLICATIONS_DECIDE]);

        CreatorServices::decideApplication()->handle($decider, $applicationId, ApplicationStatus::UNDER_REVIEW);

        return [$applicationId, $applicantId, $decider];
    }

    private function shieldUser(string $prefix): int
    {
        helper('auth');

        $users = model(\CodeIgniter\Shield\Models\UserModel::class);
        $user  = new \CodeIgniter\Shield\Entities\User();
        $user->fill([
            'username' => substr($prefix . '-' . bin2hex(random_bytes(3)), 0, 30),
            'email'    => $prefix . '-' . bin2hex(random_bytes(4)) . '@example.test',
            'password' => 'Secret1234!',
        ]);
        $users->save($user);

        return (int) $users->getInsertID();
    }

    private function groupRows(int $userId): int
    {
        return db()->table('auth_groups_users')->where('user_id', $userId)->where('group', 'creator')->countAllResults();
    }

    private function applicationStatus(int $applicationId): string
    {
        return (string) db()->table('creator_applications')->select('status')->where('id', $applicationId)->get()->getRowArray()['status'];
    }
}
