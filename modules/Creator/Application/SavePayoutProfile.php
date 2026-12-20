<?php

declare(strict_types=1);

namespace Modules\Creator\Application;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Contracts\AuditWriterInterface;
use Modules\Creator\Domain\Contracts\CreatorPayoutProfileRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorPayoutProfile;

/**
 * Save the actor's own payout profile (CRT-005).
 *
 * Ownership re-verified (CRT-004). Sensitive fields are encrypted AT REST
 * inside the payout repository (service('encrypter'); key from environment
 * only) — this use case only ever sees plaintext in memory and writes an
 * audit record WITHOUT any account values (identifiers + field names).
 * No outbox event: the PRD defines no payout-profile domain event.
 *
 * Phase-6 invalidation strategy (PRD §15.2): NONE — private payout
 * data never feeds a public seam.
 *
 * @covers CRT-004 CRT-005
 */
final class SavePayoutProfile
{
    public function __construct(
        private readonly CreatorPayoutProfileRepositoryInterface $payoutProfiles,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param string $payoutMethod   generic channel label (values TBD DEC-011)
     * @param string $accountHolder  account holder name (sensitive)
     * @param string $accountNumber  account number (sensitive)
     * @param string|null $routingCode provider routing code (sensitive; TBD DEC-011)
     *
     * @throws AuthorizationDeniedException actor does not own this user scope
     */
    public function handle(
        ActorContext $actor,
        int $userId,
        string $payoutMethod,
        string $accountHolder,
        string $accountNumber,
        ?string $routingCode = null,
    ): CreatorPayoutProfile {
        // Object-level ownership guard BEFORE any read/write (RBAC-REQ-04).
        Authorizer::forActor($actor)->requireOwnership($userId);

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

        $db = db_connect();
        $db->transBegin();

        try {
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

            $db->transCommit();

            return $stored;
        } catch (\Throwable $exception) {
            $db->transRollback();
            throw $exception;
        }
    }
}
