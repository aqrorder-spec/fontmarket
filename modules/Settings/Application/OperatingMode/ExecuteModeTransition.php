<?php

declare(strict_types=1);

namespace Modules\Settings\Application\OperatingMode;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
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
use Modules\Settings\Domain\Events\MarketplaceOperatingModeChanged;
use Modules\Settings\Domain\OperatingMode\InvalidModeTransition;
use Modules\Settings\Domain\OperatingMode\MarketplaceCapabilityRegistry;
use Modules\Settings\Domain\OperatingMode\ModeTransition;
use Modules\Settings\Domain\OperatingMode\ModeTransitionNotFound;

/**
 * Execute an approved mode transition (MOM-05/06 — the SSOT §8.2 steps
 * 7-12, §8.5):
 *
 *   - re-runs the CRITICAL checks first: a stale preflight FAILS the
 *     transition with PREFLIGHT_STALE (new blockers appeared since
 *     approval);
 *   - claims the transition APPROVED→EXECUTING (the persisted marker);
 *   - ONE AtomicTransaction: the new immutable version snapshot (target
 *     mode), the compare-and-swap of the active mode + pointer (a raced
 *     publication conflicts — nothing partial), audit + the
 *     MarketplaceOperatingModeChanged outbox event;
 *   - verifies the RUNTIME POSTCONDITIONS (re-read: active version +
 *     mode) and marks COMPLETED only when they hold (T-11);
 *   - crash recovery (T-10): re-invoking an EXECUTING transition checks
 *     the postconditions first — landed atomically → COMPLETE; nothing
 *     landed → the idempotent re-execution. No duplicate effects either
 *     way (the atomic boundary is the lease).
 *
 * The executor is the ONLY publication path that changes the operating
 * mode (the publisher refuses mode changes — T-12: reversal requires a
 * NEW transition record, never a mode-string flip).
 *
 * @covers MOM-05 MOM-06
 */
final class ExecuteModeTransition
{
    /** The internal marker the CAS-race arm throws inside the boundary. */
    private const VERSION_RACED = 'VERSION_RACED';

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
     * @throws AuthorizationDeniedException missing marketplace.mode.approve
     * @throws ModeTransitionNotFound        unknown id
     * @throws InvalidModeTransition         not APPROVED / raced claims
     * @throws CapabilityException           no active configuration
     *
     * @return ModeTransition the transition's final state (COMPLETED, FAILED, or the recovered verdict)
     */
    public function handle(ActorContext $actor, int $transitionId): ModeTransition
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::MARKETPLACE_MODE_APPROVE);

        $transition = $this->transitions->find($transitionId);

        if ($transition === null) {
            throw ModeTransitionNotFound::forId($transitionId);
        }

        // Idempotent duplicates: the existing record IS the answer (§8.5).
        if ($transition->status->isTerminal()) {
            return $transition;
        }

        // Crash recovery (T-10): an EXECUTING transition either landed
        // atomically (the postconditions prove it → COMPLETE) or landed
        // nothing (the boundary is atomic — re-execute idempotently).
        if ($transition->status->value === 'EXECUTING') {
            return $this->recover($transition, $actor);
        }

        if ($transition->status->value !== 'APPROVED') {
            throw InvalidModeTransition::notApproved($transitionId, $transition->status->value);
        }

        return $this->execute($transition, $actor);
    }

    private function execute(ModeTransition $transition, ActorContext $actor): ModeTransition
    {
        // (§8.2 step 7) Re-run the critical checks: a stale preflight
        // FAILS the transition — new blockers appeared since approval.
        $fresh = $this->preflight->run($transition->fromMode, $transition->toMode);

        if (! $fresh->passes()) {
            return $this->fail($transition, $actor, 'PREFLIGHT_STALE', sprintf(
                'blockers appeared since approval: %s',
                implode(', ', array_map(static fn ($check): string => $check->check, $fresh->blockers())),
            ));
        }

        $now = $this->clock->nowString();

        // Claim the transition (the persisted execution marker).
        $claimed = $this->transitions->moveStatus(
            $transition->id,
            'APPROVED',
            'EXECUTING',
            ['executed_by' => $actor->userId, 'started_at' => $now],
        );

        if (! $claimed) {
            $raced = $this->transitions->find($transition->id);

            throw InvalidModeTransition::notApproved($transition->id, $raced?->status->value ?? 'UNKNOWN');
        }

        return $this->proceed($transition, $actor);
    }

    /**
     * The publication phase shared by the executing and recovery paths:
     * the critical re-check, the ONE atomic mode-change publication, the
     * postcondition verification.
     */
    private function proceed(ModeTransition $transition, ActorContext $actor): ModeTransition
    {
        try {
            $newVersion = $this->publishAtomically($transition, $actor, $this->clock->nowString());
        } catch (VersionRacedMarker) {
            // The CAS-race arm: the boundary rolled back WHOLESALE —
            // nothing partial (the no-partial-write contract).
            return $this->fail(
                $transition,
                $actor,
                'VERSION_CONFLICT',
                'the active configuration version raced past the approved transition (another publication landed); retry with a new transition',
            );
        }

        // (§8.2 step 12) The RUNTIME postconditions decide COMPLETED —
        // never the commit alone (T-11).
        return $this->verifyPostconditions($transition, $actor, $newVersion);
    }

    private function recover(ModeTransition $transition, ActorContext $actor): ModeTransition
    {
        // Landed atomically? The settings row itself is the evidence.
        $settings = db()->table('marketplace_settings')
            ->where('id', $transition->marketplaceSettingId)
            ->get()
            ->getFirstRow('array');

        if ($settings !== null && (string) $settings['operating_mode'] === $transition->toMode->value) {
            // The atomic publication landed before the crash; only the
            // completion marker is missing. No side effects re-run.
            return $this->verifyPostconditions($transition, $actor, (int) $settings['active_config_version']);
        }

        // Nothing landed (the boundary is atomic): the idempotent
        // re-execution — the critical re-check runs again (a stale
        // preflight fails the transition), then the publication CAS
        // guards the rest. No claim: the crash already left the marker.
        $fresh = $this->preflight->run($transition->fromMode, $transition->toMode);

        if (! $fresh->passes()) {
            return $this->fail($transition, $actor, 'PREFLIGHT_STALE', sprintf(
                'blockers appeared before recovery execution: %s',
                implode(', ', array_map(static fn ($check): string => $check->check, $fresh->blockers())),
            ));
        }

        return $this->proceed($transition, $actor);
    }

    /**
     * The ONE atomic mode-change publication (§8.2 steps 8-10): the new
     * immutable version snapshot + the mode/pointer compare-and-swap +
     * audit + the MarketplaceOperatingModeChanged outbox event.
     *
     * @throws VersionRacedMarker the CAS raced (the boundary rolled back wholesale)
     */
    private function publishAtomically(ModeTransition $transition, ActorContext $actor, string $now): int
    {
        return AtomicTransaction::run(
            'marketplace_mode_transitions#' . $transition->id,
            function () use ($transition, $actor, $now): int {
                // The canonical post-lock state (the F-06 discipline: the
                // anchor read lives INSIDE the boundary).
                $settings = db()->table('marketplace_settings')
                    ->where('id', $transition->marketplaceSettingId)
                    ->get()
                    ->getFirstRow('array');

                if ($settings === null) {
                    throw CapabilityException::configMissing(MarketplaceKeys::FONTMARKET);
                }

                $expected   = (int) $settings['active_config_version'];
                $newVersion = $expected + 1;
                $target     = $transition->toMode;

                // (1) The new immutable version snapshot — target mode +
                // the registry's defaults for it (the canonical shape the
                // MOM-02 seed and the publisher write).
                db()->table('marketplace_setting_versions')->insert([
                    'marketplace_setting_id' => $transition->marketplaceSettingId,
                    'version_number'         => $newVersion,
                    'operating_mode'         => $target->value,
                    'config_payload'         => json_encode([
                        'operating_mode'   => $target->value,
                        'registry_version' => MarketplaceCapabilityRegistry::REGISTRY_VERSION,
                        'defaults'         => $this->frozenDefaults($target),
                        'overrides'        => [],
                    ], JSON_THROW_ON_ERROR),
                    'registry_version' => MarketplaceCapabilityRegistry::REGISTRY_VERSION,
                    'status'           => 'PUBLISHED',
                    'change_reason'    => sprintf(
                        'Mode transition %d (%s -> %s) by actor %d.',
                        $transition->id,
                        $transition->fromMode->value,
                        $target->value,
                        (int) $actor->userId,
                    ),
                    'created_by'   => $actor->userId,
                    'approved_by'  => $actor->userId,
                    'published_at' => $now,
                    'created_at'   => $now,
                ]);

                // (2) The compare-and-swap: mode + pointer together — a
                // raced publication moves NOTHING (this boundary rolls
                // back wholesale).
                db()->table('marketplace_settings')
                    ->where('id', $transition->marketplaceSettingId)
                    ->where('active_config_version', $expected)
                    ->update([
                        'operating_mode'       => $target->value,
                        'active_config_version' => $newVersion,
                        'updated_at'           => $now,
                    ]);

                if (db()->affectedRows() === 0) {
                    throw new VersionRacedMarker();
                }

                // (3) Audit + the mode-changed outbox event join the same
                // boundary (§8.2 step 10).
                $this->audit->record(
                    'settings.marketplace_operating_mode_changed',
                    'marketplace_mode_transitions',
                    $transition->id,
                    [
                        'from_mode'     => $transition->fromMode->value,
                        'to_mode'       => $target->value,
                        'new_version'   => $newVersion,
                        'executed_by'   => $actor->userId,
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                $this->outbox->append(new MarketplaceOperatingModeChanged(
                    $transition->marketplaceSettingId,
                    $transition->id,
                    $transition->fromMode->value,
                    $target->value,
                    $newVersion,
                ));

                return $newVersion;
            },
        );
    }

    /**
     * (§8.2 step 12) The runtime postconditions — re-read the active
     * configuration: COMPLETED only when the pointer AND the mode hold
     * the transition's outcome (T-11: a postcondition failure never
     * marks completed). Public: the postcondition contract of a
     * transition is part of the machine's service surface (recovery and
     * inspection call it directly).
     */
    public function verifyPostconditions(ModeTransition $transition, ActorContext $actor, int $newVersion): ModeTransition
    {
        $settings = db()->table('marketplace_settings')
            ->where('id', $transition->marketplaceSettingId)
            ->get()
            ->getFirstRow('array');

        $holds = $settings !== null
            && (string) $settings['operating_mode'] === $transition->toMode->value
            && (int) $settings['active_config_version'] === $newVersion;

        if (! $holds) {
            return $this->fail(
                $transition,
                $actor,
                'POSTCONDITION_FAILED',
                sprintf(
                    'postcondition mismatch after publication: expected mode %s @ v%d, read %s @ v%s',
                    $transition->toMode->value,
                    $newVersion,
                    $settings['operating_mode'] ?? 'n/a',
                    $settings['active_config_version'] ?? 'n/a',
                ),
            );
        }

        $now = $this->clock->nowString();

        $completed = AtomicTransaction::run(
            'marketplace_mode_transitions#' . $transition->id,
            function () use ($transition, $actor, $newVersion, $now): bool {
                $moved = $this->transitions->moveStatus(
                    $transition->id,
                    'EXECUTING',
                    'COMPLETED',
                    ['completed_at' => $now],
                );

                if (! $moved) {
                    return false;
                }

                $this->audit->record(
                    'settings.marketplace_mode_transition_completed',
                    'marketplace_mode_transitions',
                    $transition->id,
                    [
                        'to_mode'       => $transition->toMode->value,
                        'new_version'   => $newVersion,
                        'executed_by'   => $actor->userId,
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                return true;
            },
        );

        // MOM-07 (§10): the mode change is FINAL — the marketplace cache
        // generation bump AFTER the completion commit (a rollback never
        // drops a live entry; the publication itself bumped nothing yet).
        CacheAside::invalidate(CacheNamespaces::MARKETPLACE);

        $final = $this->transitions->find($transition->id);

        assert($final !== null);

        // A false $completed only means the completion CAS raced past
        // EXECUTING (another process completed it) — the re-read IS the
        // authoritative verdict either way.
        return $final;
    }

    /**
     * FAIL the transition (typed failure code + detail, audited) from
     * whichever non-terminal state it currently sits in.
     */
    private function fail(ModeTransition $transition, ActorContext $actor, string $code, string $detail): ModeTransition
    {
        $now = $this->clock->nowString();

        $moved = AtomicTransaction::run(
            'marketplace_mode_transitions#' . $transition->id,
            function () use ($transition, $actor, $code, $detail, $now): bool {
                $fields = [
                    'failure_code'   => $code,
                    'failure_detail' => $detail,
                    'completed_at'   => $now,
                ];

                // The failure may fire pre-claim (PREFLIGHT_STALE) or
                // post-claim (VERSION_CONFLICT / POSTCONDITION_FAILED).
                $moved = $this->transitions->moveStatus($transition->id, 'APPROVED', 'FAILED', $fields)
                    || $this->transitions->moveStatus($transition->id, 'EXECUTING', 'FAILED', $fields);

                if (! $moved) {
                    return false;
                }

                $this->audit->record(
                    'settings.marketplace_mode_transition_failed',
                    'marketplace_mode_transitions',
                    $transition->id,
                    [
                        'failure_code'  => $code,
                        'executed_by'  => $actor->userId,
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                return true;
            },
        );

        if (! $moved) {
            $raced = $this->transitions->find($transition->id);

            throw InvalidModeTransition::immutableTerminal($transition->id, $raced?->status->value ?? 'UNKNOWN');
        }

        $failed = $this->transitions->find($transition->id);

        assert($failed !== null);

        return $failed;
    }

    /**
     * The registry defaults frozen into the snapshot — the same shape the
     * publisher freezes (default-on keys of the target mode).
     *
     * @return array<string, bool>
     */
    private function frozenDefaults(OperatingMode $mode): array
    {
        $defaults = [];

        foreach (MarketplaceCapabilityRegistry::all() as $key => $capability) {
            if ($capability->allowsMode($mode) && $capability->defaultFor($mode)) {
                $defaults[$key] = true;
            }
        }

        return $defaults;
    }
}
