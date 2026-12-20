<?php

declare(strict_types=1);

namespace Modules\Creator\Application;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Creator\Domain\Contracts\CreatorApplicationRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorApplication;
use Modules\Creator\Domain\Enums\ApplicationStatus;
use Modules\Creator\Domain\Events\CreatorApproved;
use Modules\Creator\Domain\Exceptions\CreatorNotFound;
use Modules\Creator\Domain\Exceptions\InvalidApplicationState;
use Modules\Creator\Domain\State\ApplicationTransitions;

/**
 * Approve / reject / suspend / start-review on a creator application
 * (CRT-001 decision history + CRT-003 gated decisions).
 *
 * Authorization: creator.applications.decide (moderator/admin per
 * docs/permission-matrix.md) is required BEFORE any state mutation
 * (RBAC-REQ-03). Every transition is validated by TransitionGuard with the
 * explicit allowed-map; transitions happen only through this use case
 * (PRD §6.3 note). The CreatorApproved outbox event is appended in the
 * SAME transaction as the decision (invariant 15) — Identity subscribes to
 * it to grant the Shield creator group (cross-module contract).
 *
 * @covers CRT-001 CRT-003
 */
final class DecideApplication
{
    public function __construct(
        private readonly CreatorApplicationRepositoryInterface $applications,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param string $note reviewer note stored as decision history (never a secret)
     *
     * @throws AuthorizationDeniedException missing creator.applications.decide
     * @throws CreatorNotFound              unknown application id
     * @throws InvalidApplicationState      transition not allowed from current state
     */
    public function handle(ActorContext $actor, int $applicationId, ApplicationStatus $to, string $note = ''): CreatorApplication
    {
        // Authoritative permission check at the use-case boundary (RBAC-REQ-03).
        Authorizer::forActor($actor)->requirePermission(Permissions::CREATOR_APPLICATIONS_DECIDE);

        $application = $this->applications->findById($applicationId);

        if ($application === null) {
            throw CreatorNotFound::forApplication($applicationId);
        }

        // Explicit allowed-map validation (PRD §6.3: actor, current state, reason).
        try {
            TransitionGuard::assert(
                $application->statusValue(),
                $to->value,
                ApplicationTransitions::MAP,
                'creator_applications#' . $applicationId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidApplicationState::fromTransitionFailure($exception);
        }

        $decided = $application->withDecision(
            to: $to,
            decidedBy: $actor->userId ?? 0,
            decidedAt: $this->clock->nowString(),
            decisionNote: $note !== '' ? $note : null,
        );

        $db = db_connect();
        $db->transBegin();

        try {
            $this->applications->update($decided);

            if ($to === ApplicationStatus::APPROVED) {
                // Identity link row (creator_profiles) + cross-module event
                // share the decision transaction (invariant 15).
                $this->applications->provisionProfile($decided->userId, $decided->displayName);

                $this->outbox->append(new CreatorApproved(
                    $decided->id ?? 0,
                    $decided->userId,
                ));
            }

            $this->audit->record(
                'creator.application_decided',
                'creator_application',
                $decided->id,
                [
                    'from'           => $application->statusValue(),
                    'to'            => $to->value,
                    'decided_by'    => $actor->userId,
                    'user_id'       => $decided->userId,
                    'correlation_id' => $actor->correlationId,
                    'note_present'   => $decided->decisionNote !== null,
                ],
            );

            $db->transCommit();

            // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CREATOR_STORES);

            return $decided;
        } catch (\Throwable $exception) {
            $db->transRollback();
            throw $exception;
        }
    }
}
