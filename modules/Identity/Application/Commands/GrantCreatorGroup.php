<?php

declare(strict_types=1);

namespace Modules\Identity\Application\Commands;

use Common\Contracts\AuditWriterInterface;
use Modules\Identity\Infrastructure\ShieldUserRepository;

/**
 * Cross-module command: grant the Shield `creator` group to a user whose
 * creator application was approved (permission-matrix "Role assignment":
 * "Creator application approved → add creator group (Identity command,
 * audited)"; CRT-003 decision flow).
 *
 * Called by the `creator.application_approved` domain-event subscription
 * registered in Modules\Identity\Config\Services::register().
 *
 * Idempotent: adding a group the user already holds is a no-op that does
 * NOT re-write audit history.
 *
 * @covers PRD AUTH-005 (privilege change audited, no secrets stored)
 */
final class GrantCreatorGroup
{
    public function __construct(
        private readonly ShieldUserRepository $users,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @return bool TRUE when the group was newly granted, FALSE when it was
     *             already present (or the user does not exist — callers treat
     *             that as an idempotent no-op and log it)
     *
     * @throws \RuntimeException when the grant did NOT land (PM5-REM-01,
     *         PM-AUD-05 PM5-IDN-01): addToGroup swallows a failed statement
     *         for its logging path, so the grant is verified here — a caller's
     *         transaction must never carry an approval without its privilege.
     *         Runs inside Creator's decision transaction; an applicant the FK
     *         still guarantees is refused the same way (fail-closed).
     */
    public function handle(int $userId): bool
    {
        $added = $this->users->addToGroup($userId, 'creator');

        if ($added) {
            // Privilege change: audited with actor-less system context (the
            // decision actor is recorded by the Creator module's own audit
            // trail on the application decision — CRT-003).
            $this->audit->record('identity.group_granted', 'user', $userId, [
                'group'  => 'creator',
                'reason' => 'creator.application_approved',
            ]);

            return true;
        }

        if (! $this->users->hasGroup($userId, 'creator')) {
            throw new \RuntimeException(sprintf('The creator group grant failed for user #%d.', $userId));
        }

        return false;
    }
}
