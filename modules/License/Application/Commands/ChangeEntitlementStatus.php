<?php

declare(strict_types=1);

namespace Modules\License\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Common\Tx\TransactionFailure;
use Common\Contracts\OutboxInterface;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\License\Domain\Contracts\EntitlementRepositoryInterface;
use Modules\License\Domain\Enums\EntitlementStatus;
use Modules\License\Domain\Events\EntitlementStatusChanged;
use Modules\License\Domain\Exceptions\EntitlementNotFound;
use Modules\License\Domain\Exceptions\InvalidEntitlementStatus;
use Throwable;

/**
 * Change an entitlement's status (LIC-005): active <-> revoked, always
 * recorded, history never deleted.
 *
 * Authorization is the CALLER's job (PRD §6.3: transitions run through a
 * domain use case validating actor, current state, and reason): the command
 * takes an explicit actor id for the audit trail — the buyer self-service
 * ownership check, the future admin surface, and the future Payment/Finance
 * refund hooks (DEC-012 policy TBD) each enforce their own actor rules and
 * then invoke this parameterized command. No automatic revocation hook
 * exists in this branch.
 *
 * The transition itself is guarded here: unknown target statuses are
 * rejected (InvalidEntitlementStatus), and illegal transitions throw
 * Common\State\InvalidTransitionException (invariant 12). The change, the
 * license.entitlement_status_changed event, and the audit row share ONE
 * transaction (invariant 15).
 *
 * PM2-LIC-02 (2026-12-28): the write itself is CONDITIONAL — the
 * repository's updateStatus carries `WHERE status = expectedFrom` + the
 * affected-rows verdict, so a transition racing another writer off the
 * expected state moves NOTHING; the raced arm rolls the boundary back
 * BEFORE the canonical re-read and re-derives the typed
 * InvalidTransitionException from the row's CURRENT committed state (the
 * PM1-CHK-01 discipline: the raced write never lands, the loser records
 * no event/audit, and the racing writer's row stands).
 *
 * @covers LIC-005
 */
final class ChangeEntitlementStatus
{
    public function __construct(
        private readonly EntitlementRepositoryInterface $entitlements,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param string $to target EntitlementStatus value ('active'|'revoked')
     *
     * @throws EntitlementNotFound       entitlement id does not exist
     * @throws InvalidEntitlementStatus  $to is not a known status case
     * @throws \Common\State\InvalidTransitionException transition not in
     *         EntitlementStatus::MAP (the caller renders 409-ish semantics)
     */
    public function handle(int $actorUserId, int $entitlementId, string $to, string $reason): void
    {
        try {
            TransitionGuard::assertValidCase($to, EntitlementStatus::caseValues());
        } catch (\InvalidArgumentException) {
            // Module-typed surface instead of the generic guard exception.
            throw InvalidEntitlementStatus::forValue($to, EntitlementStatus::caseValues());
        }

        $entitlement = $this->entitlements->findById($entitlementId)
            ?? throw EntitlementNotFound::forId($entitlementId);

        $from = $entitlement->status->value;

        // Status machine: only EntitlementStatus::MAP edges are legal.
        TransitionGuard::assert($from, $to, EntitlementStatus::MAP, 'entitlement');

        $trimmedReason = trim($reason);
        $normalizedReason = $trimmedReason === '' ? null : $trimmedReason;

        $changed = $entitlement->withStatus(
            EntitlementStatus::from($to),
            $normalizedReason,
            $this->clock->now(),
        );

        $db = db_connect();
        $db->transBegin();

        try {
            // PM2-LIC-02: the CONDITIONAL write — the transition lands only
            // on a row still holding the state this command verified.
            $moved = $this->entitlements->updateStatus($changed, EntitlementStatus::from($from));

            if (! $moved) {
                // The raced arm: another writer moved the row off $from
                // between the read and this write. Roll the boundary back
                // FIRST (never read inside an aborted boundary), then
                // re-derive the typed failure from the CURRENT committed
                // state — the same vocabulary the pre-guard uses.
                $db->transRollback();

                $current = $this->entitlements->findById($entitlementId)
                    ?? throw EntitlementNotFound::forId($entitlementId);

                TransitionGuard::assert(
                    $current->status->value,
                    $to,
                    EntitlementStatus::MAP,
                    'entitlement',
                );

                // The guard PASSED on the current state: the row is back at
                // a state where the transition is legal — a genuine anomaly
                // (the row bounced through another writer's full cycle).
                // Fail loudly, never a silent success.
                throw new \RuntimeException(sprintf(
                    'entitlement %d raced off "%s" but the row is now "%s"; refusing the unverified re-write.',
                    $entitlementId,
                    $from,
                    $current->status->value,
                ));
            }

            $this->outbox->append(new EntitlementStatusChanged(
                (int) ($changed->id ?? 0),
                $from,
                $to,
                $normalizedReason,
                $this->clock->now(),
            ));

            $this->audit->record(
                'license.entitlement_status_changed',
                'entitlement',
                $changed->id,
                [
                    'from'    => $from,
                    'to'      => $to,
                    'reason'  => $normalizedReason,
                    'order_id' => $changed->orderId,
                    'buyer_id' => $changed->buyerId,
                    // Explicit actor for the trail (LIC-005: recorded, never deleted).
                    'actor_user_id' => $actorUserId,
                ],
            );

            // PM-RIDER-02 (PM3-CAT-08): the fail-closed floor — this
            // command keeps its deliberate raced-arm structure (the early
            // rollback + committed-state re-derivation), so the bare
            // primitive gains the guard the class was missing: a silently
            // failed statement can never commit through transCommit.
            if ($db->transStatus() === false) {
                throw TransactionFailure::silentFailure(
                    'license.entitlement_status#' . $entitlementId,
                );
            }

            $db->transCommit();
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
    }
}
