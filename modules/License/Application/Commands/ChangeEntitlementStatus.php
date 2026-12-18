<?php

declare(strict_types=1);

namespace Modules\License\Application\Commands;

use Common\Contracts\AuditWriterInterface;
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
            $this->entitlements->updateStatus($changed);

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

            $db->transCommit();
        } catch (Throwable $failure) {
            $db->transRollback();

            throw $failure;
        }
    }
}
