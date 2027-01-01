<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Settings\Domain\Contracts\ModeTransitionRepositoryInterface;
use Modules\Settings\Domain\OperatingMode\InvalidModeTransition;
use Modules\Settings\Domain\OperatingMode\ModeTransition;
use Modules\Settings\Domain\OperatingMode\ModeTransitionNotFound;

/**
 * Cancel a mode transition before execution (MOM-05/06 — the SSOT §8.1:
 * CANCELLED applies pre-execution; terminal states are immutable).
 *
 * @covers MOM-05 MOM-06
 */
final class CancelModeTransition
{
    /** @var list<string> the pre-execution states a cancel applies to */
    private const CANCELABLE = ['AWAITING_APPROVAL', 'APPROVED'];

    public function __construct(
        private readonly ModeTransitionRepositoryInterface $transitions,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing marketplace.mode.request
     * @throws ModeTransitionNotFound        unknown id
     * @throws InvalidModeTransition         terminal / already executing
     */
    public function handle(ActorContext $actor, int $transitionId): ModeTransition
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::MARKETPLACE_MODE_REQUEST);

        $transition = $this->transitions->find($transitionId);

        if ($transition === null) {
            throw ModeTransitionNotFound::forId($transitionId);
        }

        if (! in_array($transition->status->value, self::CANCELABLE, true)) {
            throw InvalidModeTransition::immutableTerminal($transitionId, $transition->status->value);
        }

        $now = $this->clock->nowString();

        $moved = AtomicTransaction::run(
            'marketplace_mode_transitions#' . $transitionId,
            function () use ($transition, $actor, $now): bool {
                $moved = false;

                foreach (self::CANCELABLE as $from) {
                    $moved = $moved || $this->transitions->moveStatus(
                        $transition->id,
                        $from,
                        'CANCELLED',
                        [],
                    );
                }

                if (! $moved) {
                    return false;
                }

                $this->audit->record(
                    'settings.marketplace_mode_transition_cancelled',
                    'marketplace_mode_transitions',
                    $transition->id,
                    [
                        'cancelled_by'  => $actor->userId,
                        'from_status'   => $transition->status->value,
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                return true;
            },
        );

        if (! $moved) {
            $raced = $this->transitions->find($transitionId);

            throw InvalidModeTransition::immutableTerminal($transitionId, $raced?->status->value ?? 'UNKNOWN');
        }

        $cancelled = $this->transitions->find($transitionId);

        assert($cancelled !== null);

        return $cancelled;
    }
}
