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
use Modules\Catalog\Domain\Entities\Collection;
use Modules\Catalog\Domain\Exceptions\CollectionNotFound;

/**
 * Edit a collection's curation fields (CAT-009): title, description and
 * the visibility flag. The slug is immutable (public URLs must stay
 * stable — deprecate-and-recreate if a rename is ever needed).
 *
 * @covers CAT-009
 */
final class UpdateCollection
{
    public function __construct(
        private readonly CollectionRepositoryInterface $collections,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing CATALOG_COLLECTIONS_MANAGE
     * @throws CollectionNotFound         unknown collection id
     * @throws \InvalidArgumentException   invalid title
     */
    public function handle(ActorContext $actor, int $collectionId, string $title, ?string $description = null, bool $isVisible = true): void
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CATALOG_COLLECTIONS_MANAGE);

        $existing = $this->collections->findById($collectionId) ?? throw new CollectionNotFound($collectionId);

        $edited = $existing->with(title: $title, description: $description, isVisible: $isVisible);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        AtomicTransaction::run(
            'collections#' . $collectionId,
            function () use ($edited, $collectionId, $title, $isVisible, $actor) {
            $this->collections->update($edited);

            $this->audit->record(
                'catalog.collection_updated',
                'collection',
                $collectionId,
                [
                    'title'          => $title,
                    'is_visible'      => $isVisible,
                    'correlation_id'  => $actor->correlationId,
                ],
            );

            },
        );

            // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_COLLECTIONS);
    }
}
