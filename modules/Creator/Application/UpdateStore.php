<?php

declare(strict_types=1);

namespace Modules\Creator\Application;

use Common\Authorization\ActorContext;
use Common\Authorization\Authorizer;
use Common\Authorization\AuthorizationDeniedException;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Contracts\AuditWriterInterface;
use Common\Tx\AtomicTransaction;
use Modules\Creator\Domain\Contracts\CreatorStoreRepositoryInterface;
use Modules\Creator\Domain\Entities\CreatorStore;
use Modules\Creator\Domain\Exceptions\StoreSlugTaken;

/**
 * Create or update the actor's own creator store profile (CRT-002 + CRT-004).
 *
 * Ownership is re-verified against the requested user id before any read
 * or write (IDOR): the actor must own the store they are mutating. Slug is
 * grammar-validated on the entity and uniqueness is checked scoped to the
 * table; the DB unique index is the authoritative backstop.
 *
 * Slug remains editable after publish (owner decision recorded in the task
 * brief: no immutability rule exists in the PRD).
 *
 * @covers CRT-002 CRT-004
 */
final class UpdateStore
{
    public function __construct(
        private readonly CreatorStoreRepositoryInterface $stores,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor does not own this user's store scope
     * @throws StoreSlugTaken               slug already used by another creator
     */
    public function handle(
        ActorContext $actor,
        int $userId,
        string $slug,
        string $displayName,
        ?string $tagline = null,
        ?string $bio = null,
    ): CreatorStore {
        // Object-level ownership guard BEFORE any resource load (RBAC-REQ-04).
        Authorizer::forActor($actor)->requireOwnership($userId);

        // Grammar guard runs inside the entity constructor (assertValidSlug).
        if ($this->stores->slugTakenByOther($slug, $userId)) {
            throw StoreSlugTaken::forSlug($slug);
        }

        $existing = $this->stores->findByUserId($userId);

        // PM-RIDER-01 (PM-AUD-05 PM5-CRE-03, the SubmitApplication/DecideApplication
        // recipe): the business write + its audit row share ONE AtomicTransaction
        // boundary — under `transException = false` a silent in-transaction failure
        // of the audit insert must never commit the store row (the bare
        // `transCommit()` the audit flagged committed it anyway).
        $stored = AtomicTransaction::run(
            'creator_stores#' . $userId,
            function () use ($existing, $actor, $userId, $slug, $displayName, $tagline, $bio): CreatorStore {
                if ($existing === null) {
                    $store = new CreatorStore(
                        id: null,
                        userId: $userId,
                        slug: $slug,
                        displayName: $displayName,
                        tagline: $tagline !== '' ? $tagline : null,
                        bio: $bio !== '' ? $bio : null,
                        createdAt: null,
                        updatedAt: null,
                    );

                    $stored = $this->stores->insert($store);
                    $action = 'creator.store_created';
                } else {
                    $stored = $existing->withProfile(
                        slug: $slug,
                        displayName: $displayName,
                        tagline: $tagline !== '' ? $tagline : null,
                        bio: $bio !== '' ? $bio : null,
                    );
                    $this->stores->update($stored);
                    $action = 'creator.store_updated';
                }

                // Audit WITHOUT free-text content: identifiers + field names only.
                $this->audit->record(
                    $action,
                    'creator_store',
                    $stored->id,
                    [
                        'user_id'        => $userId,
                        'slug'           => $stored->slug,
                        'fields'         => ['slug', 'display_name', 'tagline', 'bio'],
                        'correlation_id' => $actor->correlationId,
                    ],
                );

                return $stored;
            },
        );

        // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
        // AFTER the confirmed commit — a rollback must never drop a live entry.
        CacheAside::invalidate(CacheNamespaces::CREATOR_STORES);

        return $stored;
    }
}
