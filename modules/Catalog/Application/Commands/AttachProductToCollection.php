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
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Exceptions\CollectionNotFound;
use Modules\Catalog\Domain\Exceptions\InvalidCollection;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Attach a product to a collection at the tail of the curation order
 * (CAT-009; CATALOG_COLLECTIONS_MANAGE).
 *
 * Attach is allowed for a product in ANY status (pre-curation of drafts
 * is a legitimate admin workflow); the CAT-009 acceptance
 * ("rekomendasi tidak boleh mengungkap produk yang tidak published") is
 * enforced on the READ side — unpublished attached products are omitted
 * from every public projection.
 *
 * @covers CAT-009
 */
final class AttachProductToCollection
{
    public function __construct(
        private readonly CollectionRepositoryInterface $collections,
        private readonly ProductRepositoryInterface $products,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing CATALOG_COLLECTIONS_MANAGE
     * @throws CollectionNotFound         unknown collection id
     * @throws ProductNotFound            unknown product id
     * @throws InvalidCollection          product already attached
     */
    public function handle(ActorContext $actor, int $collectionId, int $productId): void
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::CATALOG_COLLECTIONS_MANAGE);

        $this->collections->findById($collectionId) ?? throw new CollectionNotFound($collectionId);
        $this->products->findById($productId) ?? throw ProductNotFound::forId($productId);

        if ($this->collections->productAttached($collectionId, $productId)) {
            throw InvalidCollection::productAlreadyAttached($collectionId, $productId);
        }

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        AtomicTransaction::run(
            'collection_products#' . $collectionId,
            function () use ($productId, $collectionId, $actor) {
            $this->collections->attachProduct($collectionId, $productId);

            $this->audit->record(
                'catalog.collection_product_attached',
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
