<?php

declare(strict_types=1);

namespace Modules\Creator\Application;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Contracts\AuditWriterInterface;
use Common\Tx\AtomicTransaction;
use Modules\Creator\Application\Contracts\CredentialVerifierInterface;
use Modules\Creator\Domain\Contracts\CreatorPayoutProfileRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorPayoutProfile;
use Modules\Creator\Domain\Exceptions\PayoutReAuthenticationRequired;

/**
 * Save the actor's own payout profile (CRT-005).
 *
 * Ownership re-verified (CRT-004) and — PM-RIDER-01 (PM-AUD-05
 * PM5-CRE-04c) — RE-AUTHENTICATED: the actor must re-confirm the
 * current password before the profile changes (PRD :1104). The verified
 * mechanism is the only credential the platform implements (the
 * password); the MFA alternative stays owner-side OPEN (AUTH-006) and
 * the CredentialVerifierInterface seam keeps it swappable.
 *
 * Sensitive fields are encrypted AT REST inside the payout repository
 * (service('encrypter'); key from environment only) — this use case only
 * ever sees plaintext in memory and writes an audit record WITHOUT any
 * account values (identifiers + field names).
 *
 * PM-RIDER-01 (PM-AUD-05 PM5-CRE-03): the repository write + audit row
 * share ONE AtomicTransaction boundary — under `transException = false`
 * a silent in-transaction failure of the audit insert must never commit
 * the payout row (the bare `transCommit()` the audit flagged committed
 * it anyway).
 *
 * No outbox event: the PRD defines no payout-profile domain event.
 * Phase-6 invalidation strategy (PRD §15.2): NONE — private payout data
 * never feeds a public seam.
 *
 * @covers CRT-004 CRT-005
 */
final class SavePayoutProfile
{
    public function __construct(
        private readonly CreatorPayoutProfileRepositoryInterface $payoutProfiles,
        private readonly AuditWriterInterface $audit,
        private readonly CredentialVerifierInterface $credentials,
    ) {
    }

    /**
     * @param string $payoutMethod   generic channel label (values TBD DEC-011)
     * @param string $accountHolder  account holder name (sensitive)
     * @param string $accountNumber  account number (sensitive)
     * @param string $currentPassword the actor's CURRENT password (re-authentication, PRD :1104)
     * @param string|null $routingCode provider routing code (sensitive; TBD DEC-011)
     *
     * @throws AuthorizationDeniedException actor does not own this user scope
     * @throws PayoutReAuthenticationRequired the presented credential did not verify
     */
    public function handle(
        ActorContext $actor,
        int $userId,
        string $payoutMethod,
        string $accountHolder,
        string $accountNumber,
        string $currentPassword,
        ?string $routingCode = null,
    ): CreatorPayoutProfile {
        // Object-level ownership guard BEFORE any read/write (RBAC-REQ-04).
        Authorizer::forActor($actor)->requireOwnership($userId);

        // PM5-CRE-04c: re-authentication BEFORE any write — a stale
        // session on a shared machine must not reach payout data.
        if (! $this->credentials->verify($userId, $currentPassword)) {
            throw PayoutReAuthenticationRequired::forUser($userId);
        }

        $profile = new CreatorPayoutProfile(
            id: null,
            userId: $userId,
            payoutMethod: $payoutMethod,
            accountHolder: $accountHolder,
            accountNumber: $accountNumber,
            routingCode: $routingCode !== '' ? $routingCode : null,
            createdAt: null,
            updatedAt: null,
        );

        // PM5-CRE-03: ONE boundary for the (encrypted) repository write and
        // its audit row.
        return AtomicTransaction::run(
            'creator_payout_profiles#' . $userId,
            function () use ($profile, $actor, $userId): CreatorPayoutProfile {
                // Repository encrypts sensitive fields inside the same transaction.
                $stored = $this->payoutProfiles->save($profile);

                // Audit WITHOUT secrets: field names only, never values (CRT-005).
                $this->audit->record(
                    'creator.payout_profile_saved',
                    'creator_payout_profile',
                    $stored->id,
                    [
                        'user_id'        => $userId,
                        'fields'         => ['payout_method', 'account_holder', 'account_number', 'routing_code'],
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                return $stored;
            },
        );
    }
}
