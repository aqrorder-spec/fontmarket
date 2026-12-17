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
     *             that as an idempotent no-op and log it).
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
        }

        return $added;
    }
}
