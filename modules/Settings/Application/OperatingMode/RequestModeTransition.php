<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Marketplace\CapabilityException;
use Common\Marketplace\MarketplaceKeys;
use Common\Marketplace\OperatingMode;
use Common\Time\Clock;
use Common\Tx\AtomicTransaction;
use Modules\Settings\Domain\Contracts\MarketplaceConfigurationRepositoryInterface;
use Modules\Settings\Domain\Contracts\ModeTransitionPreflightInterface;
use Modules\Settings\Domain\Contracts\ModeTransitionRepositoryInterface;
use Modules\Settings\Domain\Events\MarketplaceOperatingModeTransitionRequested;
use Modules\Settings\Domain\OperatingMode\InvalidModeTransition;
use Modules\Settings\Domain\OperatingMode\ModeTransition;

/**
 * Request a marketplace mode transition (MOM-05/06 — the SSOT §8.2 steps
 * 1-5): permission `marketplace.mode.request`, the no-op/open-transition
 * guards, the direction's preflight (§8.3/§8.4 — BLOCKED is a persisted
 * terminal state carrying the explicit report, never an invented
 * disposition), the immutable preflight snapshot + impact summary, and
 * the audit + outbox record — all persisted in ONE atomic boundary.
 *
 * Idempotency (§8.5): a duplicate caller-supplied key returns the
 * EXISTING transition with no second record and no side effects (A-11).
 *
 * @covers MOM-05 MOM-06
 */
final class RequestModeTransition
{
    public function __construct(
        private readonly MarketplaceConfigurationRepositoryInterface $configurations,
        private readonly ModeTransitionRepositoryInterface $transitions,
        private readonly ModeTransitionPreflightInterface $preflight,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing marketplace.mode.request
     * @throws CapabilityException          no active configuration
     * @throws InvalidModeTransition        no-op target / an open transition exists
     *
     * @return ModeTransition the persisted transition (AWAITING_APPROVAL, or BLOCKED with the report)
     */
    public function handle(ActorContext $actor, OperatingMode $target, string $reason, ?string $idempotencyKey = null): ModeTransition
    {
        // A-08 (the SSOT §9 stronger-controls mandate for mode changes):
        // an unauthorized mode request is denied AND audited — the typed
        // refusal still surfaces, the audit row records the attempt.
        try {
            Authorizer::forActor($actor)->requirePermission(Permissions::MARKETPLACE_MODE_REQUEST);
        } catch (AuthorizationDeniedException $denied) {
            $this->audit->record(
                'settings.marketplace_mode_transition_denied',
                'marketplace_settings',
                null,
                [
                    'to_mode'       => $target->value,
                    'requested_by'  => $actor->userId,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            throw $denied;
        }

        $active = $this->configurations->findActive(MarketplaceKeys::FONTMARKET);

        if ($active === null) {
            throw CapabilityException::configMissing(MarketplaceKeys::FONTMARKET);
        }

        $key = $idempotencyKey ?? ('mt-' . bin2hex(random_bytes(8)));

        // Idempotency: the existing record IS the answer (§8.5).
        $existing = $this->transitions->findByIdempotencyKey($key);

        if ($existing !== null) {
            return $existing;
        }

        $from = $active->operatingMode;

        if ($from === $target) {
            throw InvalidModeTransition::noOp($target);
        }

        $open = $this->transitions->findOpenForSetting($active->id);

        if ($open !== null) {
            throw InvalidModeTransition::openTransitionExists($open->id);
        }

        $result = $this->preflight->run($from, $target);
        $status = $result->passes() ? 'AWAITING_APPROVAL' : 'BLOCKED';

        $now = $this->clock->nowString();

        $transitionId = AtomicTransaction::run(
            'marketplace_mode_transitions#' . $active->id,
            function () use ($active, $from, $target, $key, $result, $status, $reason, $actor, $now): int {
                // (1) The durable record + the immutable preflight snapshot.
                $this->transitions->create([
                    'marketplace_setting_id' => $active->id,
                    'from_mode'              => $from->value,
                    'to_mode'                => $target->value,
                    'status'                 => $status,
                    'preflight_result'       => $result->snapshotJson(),
                    'impact_summary'         => json_encode(
                        $result->passes()
                            ? ['direction' => $from->value . '->' . $target->value, 'production_verification_required' => $result->productionVerificationRequired]
                            : ['direction' => $from->value . '->' . $target->value, 'blockers' => array_map(
                                static fn ($check): array => $check->toArray(),
                                $result->blockers(),
                            )],
                        JSON_THROW_ON_ERROR,
                    ),
                    'requested_by'   => $actor->userId,
                    'requested_at'   => $now,
                    'idempotency_key' => $key,
                ]);

                $transitionId = (int) db()->insertID();

                // (2) Audit + outbox join the same boundary.
                $this->audit->record(
                    'settings.marketplace_mode_transition_requested',
                    'marketplace_mode_transitions',
                    $transitionId,
                    [
                        'from_mode'      => $from->value,
                        'to_mode'        => $target->value,
                        'status'         => $status,
                        'requested_by'   => $actor->userId,
                        'reason_present' => $reason !== '',
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                $this->outbox->append(new MarketplaceOperatingModeTransitionRequested(
                    $active->id,
                    $transitionId,
                    $from->value,
                    $target->value,
                ));

                return $transitionId;
            },
        );

        $transition = $this->transitions->find($transitionId);

        assert($transition !== null);

        return $transition;
    }
}
