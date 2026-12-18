<?php

declare(strict_types=1);

namespace Modules\Identity\Application;

use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\Time\Clock;
use InvalidArgumentException;
use Modules\Identity\Domain\Contracts\UserProfileRepositoryInterface;
use Modules\Identity\Domain\Entities\UserProfile;
use Modules\Identity\Domain\Events\UserRegistered;
use Modules\Identity\Infrastructure\DatabaseProvider;
use Modules\Identity\Infrastructure\ShieldUserRepository;

/**
 * Registration use case (PRD AUTH-001: secure registration).
 *
 * Orchestration inside ONE database transaction (invariant 15):
 *   1. create the Shield user (password hashed by Shield on save),
 *   2. assign the default `buyer` group (permission-matrix "Role
 *      assignment": registration → buyer automatically),
 *   3. ensure the `user_profiles` row exists,
 *   4. append UserRegistered to the transactional outbox — same transaction.
 * After commit: audit `identity.user_registered` (AUTH-005).
 *
 * Presentation validates input (ValidationTrait-style rule array); this
 * handler re-asserts the domain-side well-formedness floor only.
 *
 * @covers PRD AUTH-001 AUTH-005
 */
final class RegisterUser
{
    public function __construct(
        private readonly ShieldUserRepository $users,
        private readonly UserProfileRepositoryInterface $profiles,
        private readonly DatabaseProvider $database,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @return int the new user's id (users.id)
     *
     * @throws InvalidArgumentException on malformed input (caller renders a
     *         generic error — AUTH-001: no internal details to the client)
     * @throws \RuntimeException when persistence fails; the transaction
     *         has been rolled back by then
     */
    public function handle(string $email, string $username, string $password): int
    {
        $this->assertWellFormed($email, $username, $password);

        $userId = $this->database->transact(function () use ($email, $username, $password): int {
            $userId = $this->users->createUser($email, $username, $password);

            // Default role: buyer (permission-matrix "Role assignment").
            $this->users->addToGroup($userId, 'buyer');

            // One profile row per user (UNIQUE user_id in the migration).
            $this->profiles->add(UserProfile::newForUser($userId));

            // Transactional outbox: same transaction as the state change
            // (invariant 15); payload carries no raw email (PRD §6.12).
            $this->outbox->append(new UserRegistered(
                $userId,
                UserRegistered::hashEmailDomain($email),
                $this->clock->now(),
            ));

            return $userId;
        });

        // Audit AFTER commit (append-only trail; NullAuditWriter until the
        // Admin module lands — ADR-0012). No email in the audit context.
        $this->audit->record('identity.user_registered', 'user', $userId, [
            'groups' => ['buyer'],
        ]);

        return $userId;
    }

    /**
     * Domain-side input floor (presentation owns the full rule array).
     */
    private function assertWellFormed(string $email, string $username, string $password): void
    {
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('Malformed email address.');
        }

        if ($username === '' || strlen($username) > 100) {
            throw new InvalidArgumentException('Malformed username.');
        }

        // Conservative technical floor (PRD silent on the exact policy;
        // Shield's strong-password rule also applies once installed).
        if (strlen($password) < 10) {
            throw new InvalidArgumentException('Password is too short.');
        }
    }
}
