<?php

declare(strict_types=1);

namespace Modules\Creator\Application;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\CapabilityGuardInterface;
use Common\Contracts\OutboxInterface;
use Common\Marketplace\MarketplaceKeys;
use Common\Persistence\UniqueKeyViolation;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Common\Tx\TransactionFailure;
use CodeIgniter\Database\Exceptions\DatabaseException;
use Modules\Creator\Domain\Contracts\CreatorApplicationRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorApplication;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Domain\Events\CreatorApplicationSubmitted;
use Modules\Creator\Domain\Exceptions\CreatorNotFound;
use RuntimeException;

/**
 * Submit a creator application (CRT-001).
 *
 * Ownership is implicit: the applicant IS the actor, so the use case only
 * needs the authenticated actor context (PRD invariant 2: creator mutates
 * own resources). Persists the application, then appends the
 * creator.application_submitted event and the audit record inside the SAME
 * database transaction (invariant 15, PRD §8.4).
 *
 * Phase-6 invalidation strategy (PRD §15.2): NONE — the application
 * state is not part of any public projection.
 *
 * @covers CRT-001
 */
final class SubmitApplication
{
    private const TABLE = 'creator_applications';

    /**
     * The MOM enforcement seam's seller-side half (MOM-04; A-03):
     * 'seller_onboarding' gates the SUBMISSION too — the decision flow
     * (DecideApplication) carried the other half since MOM-03. A
     * platform-level OFF refuses before any state mutation, every actor
     * included.
     */
    private const CAPABILITY_SELLER_ONBOARDING = 'seller_onboarding';

    public function __construct(
        private readonly CreatorApplicationRepositoryInterface $applications,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly CapabilityGuardInterface $capabilityGuard,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException when the actor is a guest
     * @throws RuntimeException              when an application is already in flight
     */
    public function handle(
        ActorContext $actor,
        string $displayName,
        ?string $portfolioUrl = null,
        ?string $motivation = null,
    ): CreatorApplication {
        // MOM-04 (A-03): the capability gate first — a platform-level OFF
        // is authoritative for every actor, before ownership/authz.
        $this->capabilityGuard->assertEnabled(
            MarketplaceKeys::FONTMARKET,
            self::CAPABILITY_SELLER_ONBOARDING,
        );

        $userId = $actor->userId;

        if ($userId === null) {
            throw AuthorizationDeniedException::forResource(null);
        }

        $authorizer = Authorizer::forActor($actor);

        // The applicant must be the authenticated user (guests cannot apply).
        $authorizer->requireOwnership($userId);

        // Minimal duplicate policy (PRD silent on re-application rules):
        // block only while an application is pending/in review or already
        // approved; rejected applicants may submit a new application row
        // (decision history preserved as separate rows).
        $latest = $this->applications->findLatestByUserId($userId);

        if ($latest !== null && $latest->blocksNewSubmission()) {
            throw new RuntimeException('A creator application is already pending or already approved for this account.');
        }

        $application = new CreatorApplication(
            id: null,
            userId: $userId,
            displayName: $displayName,
            portfolioUrl: $portfolioUrl !== '' ? $portfolioUrl : null,
            motivation: $motivation !== '' ? $motivation : null,
            status: ApplicationStatus::SUBMITTED,
            submittedAt: $this->clock->nowString(),
            decidedBy: null,
            decidedAt: null,
            decisionNote: null,
            createdAt: null,
            updatedAt: null,
        );

        // PM5-REM-02 (PM-AUD-05 PM5-CRE-01): the duplicate race is anchored
        // in the DATABASE — creator_applications.open_user_id (generated,
        // UNIQUE on the open statuses) — so the raced duplicate is
        // CLASSIFIED (UniqueKeyViolation::onTable), VERIFIED by the
        // re-read, and answered as the SAME pending refusal the pre-check
        // speaks. The loser never sees a database error, never a 500. The
        // writes run under AtomicTransaction (TXN-001 — the bare
        // transBegin/transCommit pair is gone; the CRE-03 rider).
        try {
            return AtomicTransaction::run(
                'creator_apply#' . $userId,
                function () use ($application, $actor): \Modules\Creator\Domain\Entities\CreatorApplication {
                    $stored = $this->applications->insert($application);

                    // Outbox event + audit row share the submission
                    // transaction (invariant 15).
                    $this->outbox->append(new CreatorApplicationSubmitted(
                        $stored->id ?? 0,
                        $stored->userId,
                    ));

                    $this->audit->record(
                        'creator.application_submitted',
                        'creator_application',
                        $stored->id,
                        [
                            'user_id'        => $stored->userId,
                            'application_id' => $stored->id,
                            'correlation_id' => $actor->correlationId,
                        ],
                    );

                    return $stored;
                },
            );
        } catch (DatabaseException | TransactionFailure | CreatorNotFound $collision) {
            // The two CI4 failure shapes (the PM2-LIC-03 lesson class):
            // the THROWN DatabaseException — classified through
            // UniqueKeyViolation::onTable — and the repository's SILENT
            // insertID-0 posture (the post-insert re-read answers
            // CreatorNotFound). Both arms VERIFY by the anchor re-read: a
            // blocking row answers the SAME typed pending refusal the
            // pre-check speaks; anything else rethrows (fail-closed).
            if ($collision instanceof CreatorNotFound || UniqueKeyViolation::onTable($collision, self::TABLE)) {
                $latest = $this->applications->findLatestByUserId($userId);

                if ($latest !== null && $latest->blocksNewSubmission()) {
                    throw new RuntimeException('A creator application is already pending or already approved for this account.');
                }
            }

            throw $collision;
        }
    }
}
