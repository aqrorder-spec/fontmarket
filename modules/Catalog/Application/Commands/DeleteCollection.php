<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Tx\AtomicTransaction;
use Common\Cache\CacheNamespaces;
use Common\Contracts\AuditWriterInterface;
use Modules\Catalog\Domain\Contracts\CollectionRepositoryInterface;
use Modules\Catalog\Domain\Exceptions\CollectionNotFound;

/**
 * Delete a collection and its ordered product map (CAT-009). Physical
 * delete of the curation rows only — attached products are untouched
 * (the map rows cascade in the repository, both inside the command's
 * transaction).
 *
 * @covers CAT-009
 */
final class DeleteCollection
{
    public function __construct(
        private readonly CollectionRepositoryInterface $collections,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing CATALOG_COLLECTIONS_MANAGE
     * @throws CollectionNotFound         unknown collection id
     */
    public function handle(ActorContext $actor, int $collectionId): void
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CATALOG_COLLECTIONS_MANAGE);

        $existing = $this->collections->findById($collectionId) ?? throw new CollectionNotFound($collectionId);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        AtomicTransaction::run(
            'collections#' . $collectionId,
            function () use ($existing, $collectionId, $actor) {
            $this->collections->delete($existing->id ?? $collectionId);

            $this->audit->record(
                'catalog.collection_deleted',
                'collection',
                $collectionId,
                [
                    'slug'           => $existing->slug,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            },
        );

            // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_COLLECTIONS);
    }
}
