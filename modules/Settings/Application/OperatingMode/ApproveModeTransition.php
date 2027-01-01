<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Settings\Domain\Contracts\ModeTransitionRepositoryInterface;
use Modules\Settings\Domain\Events\MarketplaceOperatingModeTransitionApproved;
use Modules\Settings\Domain\OperatingMode\InvalidModeTransition;
use Modules\Settings\Domain\OperatingMode\ModeTransition;
use Modules\Settings\Domain\OperatingMode\ModeTransitionNotFound;

/**
 * Approve a mode transition (MOM-05/06 — the SSOT §8.2 step 6): the
 * maker-checker gate — a DIFFERENT authorized actor than the requester
 * (A-09: the same actor requesting and approving is rejected), the
 * AWAITING_APPROVAL state gate, the compare-and-set status move, and the
 * audit + outbox record.
 *
 * @covers MOM-05 MOM-06
 */
final class ApproveModeTransition
{
    public function __construct(
        private readonly ModeTransitionRepositoryInterface $transitions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing marketplace.mode.approve
     * @throws ModeTransitionNotFound        unknown id
     * @throws InvalidModeTransition         not AWAITING_APPROVAL / terminal / maker-checker violation
     */
    public function handle(ActorContext $actor, int $transitionId): ModeTransition
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::MARKETPLACE_MODE_APPROVE);

        $transition = $this->transitions->find($transitionId);

        if ($transition === null) {
            throw ModeTransitionNotFound::forId($transitionId);
        }

        if ($transition->status->isTerminal()) {
            throw InvalidModeTransition::immutableTerminal($transitionId, $transition->status->value);
        }

        if ($transition->status->value !== 'AWAITING_APPROVAL') {
            throw InvalidModeTransition::notAwaitingApproval($transitionId, $transition->status->value);
        }

        if ($transition->requestedBy !== null && $transition->requestedBy === $actor->userId) {
            throw InvalidModeTransition::makerChecker($transitionId);
        }

        $now = $this->clock->nowString();

        $moved = AtomicTransaction::run(
            'marketplace_mode_transitions#' . $transitionId,
            function () use ($transition, $actor, $now): bool {
                $moved = $this->transitions->moveStatus(
                    $transition->id,
                    'AWAITING_APPROVAL',
                    'APPROVED',
                    ['approved_by' => $actor->userId, 'approved_at' => $now],
                );

                if (! $moved) {
                    return false; // raced past the expected state — caller fails loud
                }

                $this->audit->record(
                    'settings.marketplace_mode_transition_approved',
                    'marketplace_mode_transitions',
                    $transition->id,
                    [
                        'approved_by'   => $actor->userId,
                        'requested_by'  => $transition->requestedBy,
                        'from_mode'     => $transition->fromMode->value,
                        'to_mode'       => $transition->toMode->value,
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                $this->outbox->append(new MarketplaceOperatingModeTransitionApproved(
                    $transition->marketplaceSettingId,
                    $transition->id,
                    $transition->fromMode->value,
                    $transition->toMode->value,
                ));

                return true;
            },
        );

        if (! $moved) {
            $raced = $this->transitions->find($transitionId);

            throw InvalidModeTransition::notAwaitingApproval($transitionId, $raced?->status->value ?? 'UNKNOWN');
        }

        $approved = $this->transitions->find($transitionId);

        assert($approved !== null);

        return $approved;
    }
}
