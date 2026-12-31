<?php

declare(strict_types=1);

namespace Modules\Creator\Application;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Contracts\CapabilityGuardInterface;
use Common\Cache\CacheNamespaces;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Marketplace\MarketplaceKeys;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Creator\Application\Contracts\CreatorGroupGranterInterface;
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
 * (PRD §6.3 note).
 *
 * CRT-001 (wave 3): the decision runs inside ONE three-valued-commit
 * boundary — the application row is locked FOR UPDATE, the guard and the
 * status write run against the CANONICAL post-lock state, and the write
 * itself is a CONDITIONAL transition (compare-and-set): two parallel
 * decisions on the same application cannot both land — the loser
 * re-reads the row, sees the winner's state, and fails LOUD
 * (InvalidApplicationState). The CreatorApproved outbox event + the
 * profile provisioning + the audit record join the SAME transaction
 * (invariant 15).
 *
 * @covers CRT-001 CRT-003
 */
final class DecideApplication
{
    /**
     * The MOM enforcement exemplar (SSOT §7.3's own example): seller
     * onboarding is a capability — 'seller_onboarding' — and the decision
     * flow refuses BEFORE any state mutation when the marketplace
     * operating mode disables it (capability gate before the RBAC check:
     * a platform-level OFF is authoritative for every actor, admin
     * included).
     */
    private const CAPABILITY_SELLER_ONBOARDING = 'seller_onboarding';

    public function __construct(
        private readonly CreatorApplicationRepositoryInterface $applications,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
        private readonly CreatorGroupGranterInterface $groupGranter,
        private readonly CapabilityGuardInterface $capabilityGuard,
    ) {
    }

    /**
     * @param string $note reviewer note stored as decision history (never a secret)
     *
     * @throws AuthorizationDeniedException missing creator.applications.decide
     * @throws CreatorNotFound              unknown application id
     * @throws InvalidApplicationState      transition not allowed from the canonical state
     */
    public function handle(ActorContext $actor, int $applicationId, ApplicationStatus $to, string $note = ''): CreatorApplication
    {
        // MOM-03 exemplar (SSOT §7.3): the capability gate first — the
        // marketplace operating mode decides whether seller onboarding
        // exists at all; the refusal is the typed CapabilityException.
        $this->capabilityGuard->assertEnabled(
            MarketplaceKeys::FONTMARKET,
            self::CAPABILITY_SELLER_ONBOARDING,
        );

        // Authoritative permission check at the use-case boundary (RBAC-REQ-03).
        Authorizer::forActor($actor)->requirePermission(Permissions::CREATOR_APPLICATIONS_DECIDE);

        $scanned = $this->applications->findById($applicationId);

        if ($scanned === null) {
            throw CreatorNotFound::forApplication($applicationId);
        }

        // Cheap pre-check (UX + the guard contract): the AUTHORITATIVE gate
        // re-runs below against the canonical post-lock state.
        $this->assertTransition($scanned, $to);

        $decided = AtomicTransaction::run(
            'creator_applications#' . $applicationId,
            function () use ($scanned, $actor, $applicationId, $to, $note): CreatorApplication {
                // (1) CRT-001 (wave 3): serialize on the application row —
                // a parallel decision blocks until this boundary commits.
                $locked = $this->applications->lockForUpdate($applicationId);

                if ($locked === null) {
                    throw CreatorNotFound::forApplication($applicationId);
                }

                // (2) The authoritative guard on the CANONICAL state.
                $this->assertTransition($locked, $to);

                // PM-RIDER-01 (§3.4): a note-less later decision PRESERVES
                // the stored note — the single-row history keeps the
                // reviewer's earlier context instead of silently nulling it
                // (the audit's hardening note; the audit row keeps
                // note_present either way).
                $decided = $locked->withDecision(
                    to: $to,
                    decidedBy: $actor->userId ?? 0,
                    decidedAt: $this->clock->nowString(),
                    decisionNote: $note !== '' ? $note : $locked->decisionNote,
                );

                // (3) CRT-001 (wave 3): conditional status write — the
                // compare-and-set keys on the canonical state; a raced
                // application moves NOTHING.
                $moved = $this->applications->update($decided, $locked->statusValue());

                if (! $moved) {
                    throw InvalidApplicationState::fromTransitionFailure(
                        new InvalidTransitionException(
                            $locked->statusValue(),
                            $to->value,
                            'creator_applications#' . $applicationId,
                            'the application raced past the expected state (conditional update moved 0 rows)',
                        ),
                    );
                }

                if ($to === ApplicationStatus::APPROVED) {
                    // Identity link row (creator_profiles) + cross-module event
                    // share the decision transaction (invariant 15).
                    $this->applications->provisionProfile($decided->userId, $decided->displayName);

                    // PM5-REM-01 (PM-AUD-05 PM5-IDN-01): the `creator` group is
                    // part of the approval — granted HERE, inside the decision's
                    // transaction, so a failed grant fails the decision. It used
                    // to ride an outbox subscriber that swallowed the failure while
                    // the processor marked the row processed (approved without the
                    // group, never retried).
                    $this->groupGranter->grant($decided->userId);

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
                        'from'           => $locked->statusValue(),
                        'to'            => $to->value,
                        'decided_by'    => $actor->userId,
                        'user_id'       => $decided->userId,
                        'correlation_id' => $actor->correlationId,
                        'note_present'   => $decided->decisionNote !== null,
                    ],
                );

                return $decided;
            },
        );

        // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
        // AFTER commit — a rollback must never drop a live entry.
        CacheAside::invalidate(CacheNamespaces::CREATOR_STORES);

        return $decided;
    }

    /**
     * @throws InvalidApplicationState
     */
    private function assertTransition(CreatorApplication $application, ApplicationStatus $to): void
    {
        // Explicit allowed-map validation (PRD §6.3: actor, current state, reason).
        try {
            TransitionGuard::assert(
                $application->statusValue(),
                $to->value,
                ApplicationTransitions::MAP,
                'creator_applications#' . (string) $application->id,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidApplicationState::fromTransitionFailure($exception);
        }
    }
}
