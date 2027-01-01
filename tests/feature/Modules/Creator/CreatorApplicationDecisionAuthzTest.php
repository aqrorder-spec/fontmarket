<?php

declare(strict_types=1);

namespace Tests\Feature\Modules\Creator;

use CodeIgniter\Test\DatabaseTestTrait;
use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Modules\Creator\Application\DecideApplication;
use Modules\Creator\Application\SubmitApplication;
use Modules\Creator\Domain\Entities\CreatorApplication;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Domain\Events\CreatorApproved;
use Modules\Creator\Domain\Events\CreatorApplicationSubmitted;
use Modules\Creator\Domain\Exceptions\CreatorNotFound;
use Modules\Creator\Domain\Exceptions\InvalidApplicationState;
use Modules\Creator\Infrastructure\Repositories\CreatorApplicationRepository;
use Tests\Support\Creator\FixedClock;
use Tests\Support\Creator\SpyAuditWriter;
use Tests\Support\Creator\SpyOutbox;
use Tests\Support\TestCase;
use Tests\Support\Creator\CreatorTestDatabase;
use Tests\Support\Creator\SpyCreatorGroupGranter;

/**
 * CRT-003 decision authorization + decision-history + outbox contract.
 *
 * Drives the application boundary (use case + authorization + repositories
 * + spies on the real SQLite tests group). Full HTTP-client coverage with
 * Shield sessions lands with the Identity module (NEEDS_REVIEW; the
 * authoritative permission check lives here at the use-case boundary —
 * RBAC-REQ-03).
 *
 * @covers CRT-001
 * @covers CRT-003
 */
final class CreatorApplicationDecisionAuthzTest extends TestCase
{
    use DatabaseTestTrait;

    /**
     * @var list<string>|string
     */
    protected $namespace = 'Modules\Creator';

    private const APPLICANT = 7;
    private const MODERATOR = 2;
    private const BYSTANDER = 9;

    private SpyOutbox $outbox;

    private SpyAuditWriter $audit;

    private SubmitApplication $submit;

    private DecideApplication $decide;

    protected function setUp(): void
    {
        parent::setUp();

        CreatorTestDatabase::stage([self::APPLICANT, self::MODERATOR, self::BYSTANDER]);

        $this->outbox = new SpyOutbox();
        $this->audit  = new SpyAuditWriter();

        $applications   = new CreatorApplicationRepository(new FixedClock());
        $this->submit   = new SubmitApplication($applications, $this->outbox, $this->audit, new FixedClock(), service('capabilityGuard'));
        $this->decide   = new DecideApplication($applications, $this->outbox, $this->audit, new FixedClock(), new SpyCreatorGroupGranter(), service('capabilityGuard'));
    }

    public function testOnlyDecidersMayDecide(): void
    {
        $application = $this->submit->handle($this->applicant(), 'Ghost Foundry');

        $this->expectException(AuthorizationDeniedException::class);
        $this->decide->handle($this->bystander(), $application->id ?? 0, ApplicationStatus::UNDER_REVIEW);
    }

    public function testGuestsAreDenied(): void
    {
        $this->expectException(AuthorizationDeniedException::class);
        $this->decide->handle($this->guest(), 1, ApplicationStatus::UNDER_REVIEW);
    }

    public function testSubmissionAppendsOutboxEventAndAudit(): void
    {
        $application = $this->submit->handle($this->applicant(), 'Ghost Foundry');

        self::assertCount(1, $this->outbox->events);
        self::assertInstanceOf(CreatorApplicationSubmitted::class, $this->outbox->events[0]);
        self::assertSame('creator.application_submitted', $this->outbox->events[0]->eventName());
        self::assertSame($application->id, $this->outbox->events[0]->aggregateId());
        self::assertSame(['user_id' => self::APPLICANT, 'application_id' => $application->id], $this->outbox->events[0]->payload());

        self::assertContains('creator.application_submitted', $this->audit->actions());
    }

    public function testDecisionFlowWritesHistoryOutboxAndAudit(): void
    {
        $application = $this->submit->handle($this->applicant(), 'Ghost Foundry');

        $decided = $this->decide->handle(
            $this->moderator(),
            $application->id ?? 0,
            ApplicationStatus::UNDER_REVIEW,
        );

        self::assertSame('under_review', $decided->status->value);

        $approved = $this->decide->handle(
            $this->moderator(),
            $application->id ?? 0,
            ApplicationStatus::APPROVED,
            'Solid catalog evidence.',
        );

        // CRT-001 decision history columns:
        self::assertSame('approved', $approved->status->value);
        self::assertSame(self::MODERATOR, $approved->decidedBy);
        self::assertSame('2026-12-18 10:00:00', $approved->decidedAt);
        self::assertSame('Solid catalog evidence.', $approved->decisionNote);

        // Cross-module event contract (Identity subscribes to this name):
        $approvedEvents = array_values(array_filter(
            $this->outbox->events,
            static fn (object $event): bool => $event instanceof CreatorApproved,
        ));
        self::assertCount(1, $approvedEvents);
        self::assertSame('creator.application_approved', $approvedEvents[0]->eventName());
        self::assertSame($application->id, $approvedEvents[0]->aggregateId());
        self::assertSame(['user_id' => self::APPLICANT, 'application_id' => $application->id], $approvedEvents[0]->payload());
        self::assertSame(1, $approvedEvents[0]->schemaVersion);

        // Invariant 13: privileged decision audited with actor + outcome.
        self::assertContains('creator.application_decided', $this->audit->actions());

        // Approval provisions the creator identity row (onboarding aggregate).
        $profileRow = db()->table('creator_profiles')->select('id, user_id, display_name')->where('user_id', self::APPLICANT)->get()->getRowArray();
        self::assertNotNull($profileRow);
        self::assertSame('Ghost Foundry', $profileRow['display_name']);
    }

    public function testApprovalIsProvisionedOnce(): void
    {
        $application = $this->submit->handle($this->applicant(), 'Ghost Foundry');

        $this->decide->handle($this->moderator(), $application->id ?? 0, ApplicationStatus::UNDER_REVIEW);
        $this->decide->handle($this->moderator(), $application->id ?? 0, ApplicationStatus::APPROVED);

        $count = db()->table('creator_profiles')->where('user_id', self::APPLICANT)->countAllResults();

        self::assertSame(1, $count, 'provisionProfile is idempotent by user_id.');
    }

    public function testDirectApprovalFromSubmittedIsRejected(): void
    {
        $application = $this->submit->handle($this->applicant(), 'Ghost Foundry');

        $this->expectException(InvalidApplicationState::class);
        $this->decide->handle($this->moderator(), $application->id ?? 0, ApplicationStatus::APPROVED);
    }

    public function testUnknownApplicationIsNotFound(): void
    {
        $this->expectException(CreatorNotFound::class);
        $this->decide->handle($this->moderator(), 424242, ApplicationStatus::UNDER_REVIEW);
    }

    public function testSuspensionAfterApprovalHidesCreatorRights(): void
    {
        $application = $this->submit->handle($this->applicant(), 'Ghost Foundry');
        $this->decide->handle($this->moderator(), $application->id ?? 0, ApplicationStatus::UNDER_REVIEW);
        $this->decide->handle($this->moderator(), $application->id ?? 0, ApplicationStatus::APPROVED);

        $suspended = $this->decide->handle($this->moderator(), $application->id ?? 0, ApplicationStatus::SUSPENDED);

        self::assertSame('suspended', $suspended->status->value);
        self::assertFalse($suspended->grantsPublicStoreVisibility());
    }

    public function testDuplicateSubmissionIsBlockedWhilePending(): void
    {
        $this->submit->handle($this->applicant(), 'Ghost Foundry');

        $this->expectException(\RuntimeException::class);
        $this->submit->handle($this->applicant(), 'Second attempt');
    }

    private function applicant(): ActorContext
    {
        return $this->actorContext(self::APPLICANT, ['buyer'], [Permissions::CHECKOUT_EXECUTE]);
    }

    private function moderator(): ActorContext
    {
        return $this->actorContext(
            self::MODERATOR,
            ['moderator'],
            [Permissions::CREATOR_APPLICATIONS_DECIDE, Permissions::CATALOG_PUBLIC_READ],
        );
    }

    private function bystander(): ActorContext
    {
        return $this->actorContext(self::BYSTANDER, ['buyer'], [Permissions::CHECKOUT_EXECUTE]);
    }

    private function guest(): ActorContext
    {
        return $this->actorContext(null, [], []);
    }

    // ----------------------------------------------------------------
    // CRT-001 (wave 3): the decision race — the conditional write
    // ----------------------------------------------------------------

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-CRE-02a): the repository's CAS refusal arm
     * — update() answers FALSE after a real lockForUpdate (the row moved
     * under the lock between the canonical read and the conditional
     * write): the command fails LOUD (InvalidApplicationState) and writes
     * NOTHING (no history, no outbox, no audit, no profile).
     */
    public function testACompareAndSetMissWritesNothing(): void
    {
        $application = $this->submit->handle($this->applicant(), 'Ghost Foundry');

        $holding = new HoldingCreatorApplicationRepository(new CreatorApplicationRepository(new FixedClock()));
        $holding->answerUpdateWithFalse = true;
        $holding->applicationId = (int) $application->id;

        $decide = new DecideApplication($holding, $this->outbox, $this->audit, new FixedClock(), new SpyCreatorGroupGranter(), service('capabilityGuard'));

        try {
            $decide->handle($this->moderator(), (int) $application->id, ApplicationStatus::UNDER_REVIEW);
            self::fail('The CAS-miss decision must surface the typed failure.');
        } catch (InvalidApplicationState $failure) {
            self::assertStringContainsString('raced past the expected state', $failure->getMessage());
        }

        // NOTHING landed: the CAS refusal writes no row on any seam.
        self::assertSame(['creator.application_submitted'], array_map(
            static fn ($event): string => $event->eventName(),
            $this->outbox->events,
        ), 'the outbox still carries ONLY the submission event.');
        self::assertNotContains('creator.application_decided', $this->audit->actions());
        self::assertSame(0, db()->table('creator_profiles')->countAllResults());
        self::assertSame('submitted', db()->table('creator_applications')->where('id', $application->id)->get()->getRowArray()['status']);
    }

    /**
     * PM5-REM-02 (PM-AUD-05 PM5-CRE-01): the duplicate-application shape is
     * refused AS PENDING — the racing duplicate insert (classified through
     * UniqueKeyViolation on creator_applications, verified by the re-read)
     * answers the SAME pending refusal the check-then-insert window speaks,
     * never a raw database error.
     */
    public function testADuplicateApplicationShapeIsRefusedAsPending(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('already pending');

        $repository = new CreatorApplicationRepository(new FixedClock());

        $duplicateInserting = new DuplicateInsertCreatorApplicationRepository($repository);
        $duplicateInserting->pendingRow = $repository->insert(new \Modules\Creator\Domain\Entities\CreatorApplication(
            id: null,
            userId: self::APPLICANT,
            displayName: 'Ghost Foundry',
            portfolioUrl: null,
            motivation: null,
            status: ApplicationStatus::SUBMITTED,
            submittedAt: '2026-12-18 10:00:00',
            decidedBy: null,
            decidedAt: null,
            decisionNote: null,
            createdAt: null,
            updatedAt: null,
        ));

        $submit = new SubmitApplication($duplicateInserting, $this->outbox, $this->audit, new FixedClock(), service('capabilityGuard'));

        $submit->handle($this->applicant(), 'Ghost Foundry');
    }

    public function testADecisionRacingAParallelDecisionFailsLoudAndWritesNothing(): void
    {
        $application = $this->submit->handle($this->applicant(), 'Ghost Foundry');

        // A parallel moderator's decision commits BETWEEN this command's
        // scan and its conditional write: the canonical state is already
        // 'under_review'. (The decision's row-level write discipline — the
        // parallel decision itself is observable on the real engine by
        // CreatorDecisionRaceMySqlTest.)
        db()->table('creator_applications')->where('id', $application->id)->update([
            'status'     => 'under_review',
            'decided_by' => self::BYSTANDER,
            'decided_at' => '2026-12-23 12:00:00',
        ]);

        try {
            $this->decide->handle(
                $this->moderator(),
                $application->id ?? 0,
                ApplicationStatus::UNDER_REVIEW,
            );

            self::fail('The raced decision must surface the typed failure.');
        } catch (InvalidApplicationState $failure) {
            self::assertStringContainsString('under_review', $failure->getMessage());
        }

        // The winner's state stands: still 'under_review', decided by the
        // parallel moderator, and NO second outbox event / audit row landed.
        $row = db()->table('creator_applications')->where('id', $application->id)->get()->getRowArray();

        self::assertSame('under_review', $row['status']);
        self::assertSame(self::BYSTANDER, (int) $row['decided_by']);
        self::assertNotContains('creator.application_decided', $this->audit->actions());

        // The outbox still carries ONLY the submission event.
        self::assertSame(['creator.application_submitted'], array_map(
            static fn ($event): string => $event->eventName(),
            $this->outbox->events,
        ));
    }
}

/**
 * PM5-REM-02 (PM5-CRE-02a) lane double: WRAPS the real repository (final —
 * the 530febb lesson) whose conditional update() answers FALSE (the
 * CAS-miss arm — the row raced past the expected state between the
 * locked read and the write).
 */
final class HoldingCreatorApplicationRepository implements \Modules\Creator\Domain\Contracts\CreatorApplicationRepositoryInterface
{
    public bool $answerUpdateWithFalse = false;

    public ?int $applicationId = null;

    public function __construct(private readonly CreatorApplicationRepository $inner)
    {
    }

    public function insert(CreatorApplication $application): CreatorApplication
    {
        return $this->inner->insert($application);
    }

    public function update(CreatorApplication $application, ?string $expectedStatus = null): bool
    {
        if ($this->answerUpdateWithFalse && $application->id === $this->applicationId) {
            return false;
        }

        return $this->inner->update($application, $expectedStatus);
    }

    public function lockForUpdate(int $applicationId): ?CreatorApplication
    {
        return $this->inner->lockForUpdate($applicationId);
    }

    public function findById(int $id): ?CreatorApplication
    {
        return $this->inner->findById($id);
    }

    public function findLatestByUserId(int $userId): ?CreatorApplication
    {
        return $this->inner->findLatestByUserId($userId);
    }

    public function listPending(\Common\Pagination\PageRequest $page): \Common\Pagination\PageResult
    {
        return $this->inner->listPending($page);
    }

    public function existsApprovedForUser(int $userId): bool
    {
        return $this->inner->existsApprovedForUser($userId);
    }

    public function provisionProfile(int $userId, string $displayName): void
    {
        $this->inner->provisionProfile($userId, $displayName);
    }
}

/**
 * PM5-REM-02 (PM5-CRE-01) lane double: WRAPS the real repository (final —
 * the 530febb lesson) with the losing writer's interleaving — the pre-check
 * reads the STALE null (no open application yet), the insert dies with the
 * duplicate-key shape UniqueKeyViolation recognises on creator_applications
 * (the racing writer committed first), and the command's re-read finds the
 * pending row.
 */
final class DuplicateInsertCreatorApplicationRepository implements \Modules\Creator\Domain\Contracts\CreatorApplicationRepositoryInterface
{
    /** The pending row the racing writer committed (staged in the real store). */
    public ?CreatorApplication $pendingRow = null;

    private int $reads = 0;

    public function __construct(private readonly CreatorApplicationRepository $inner)
    {
    }

    public function insert(CreatorApplication $application): CreatorApplication
    {
        // The racing writer's row is already committed: the anchor fires.
        throw new \CodeIgniter\Database\Exceptions\DatabaseException(
            'UNIQUE constraint failed: db_creator_applications.open_user_id',
        );
    }

    public function update(CreatorApplication $application, ?string $expectedStatus = null): bool
    {
        return $this->inner->update($application, $expectedStatus);
    }

    public function lockForUpdate(int $applicationId): ?CreatorApplication
    {
        return $this->inner->lockForUpdate($applicationId);
    }

    public function findById(int $id): ?CreatorApplication
    {
        return $this->inner->findById($id);
    }

    public function findLatestByUserId(int $userId): ?CreatorApplication
    {
        ++$this->reads;

        // First read (the command's pre-check): the STALE pre-race null.
        if ($this->reads === 1) {
            return null;
        }

        // Later reads (the verify re-read after the duplicate catch): the
        // committed pending row.
        return $this->pendingRow;
    }

    public function listPending(\Common\Pagination\PageRequest $page): \Common\Pagination\PageResult
    {
        return $this->inner->listPending($page);
    }

    public function existsApprovedForUser(int $userId): bool
    {
        return $this->inner->existsApprovedForUser($userId);
    }

    public function provisionProfile(int $userId, string $displayName): void
    {
        $this->inner->provisionProfile($userId, $displayName);
    }
}
