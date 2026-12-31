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
use Modules\Catalog\Domain\Exceptions\InvalidCollection;

/**
 * Detach a product from a collection (CAT-009; CATALOG_COLLECTIONS_MANAGE).
 * The remaining rows keep their curation order (gaps in sort_order are
 * harmless — reads order by sort_order ASC, never by arithmetic).
 *
 * @covers CAT-009
 */
final class DetachProductFromCollection
{
    public function __construct(
        private readonly CollectionRepositoryInterface $collections,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing CATALOG_COLLECTIONS_MANAGE
     * @throws CollectionNotFound         unknown collection id
     * @throws InvalidCollection          product not attached
     */
    public function handle(ActorContext $actor, int $collectionId, int $productId): void
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CATALOG_COLLECTIONS_MANAGE);

        $this->collections->findById($collectionId) ?? throw new CollectionNotFound($collectionId);

        if (! $this->collections->productAttached($collectionId, $productId)) {
            throw InvalidCollection::productNotAttached($collectionId, $productId);
        }

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        AtomicTransaction::run(
            'collection_products#' . $collectionId,
            function () use ($collectionId, $productId, $actor) {
            $this->collections->detachProduct($collectionId, $productId);

            $this->audit->record(
                'catalog.collection_product_detached',
                'collection',
                $collectionId,
                [
                    'product_id'     => $productId,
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
