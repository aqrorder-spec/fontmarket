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
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Contracts\TaxonomyRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\TaxonomyType;
use Modules\Catalog\Domain\Exceptions\InvalidTaxonomyValue;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;

/**
 * Assign the product's categories and tags (CAT-003: products support
 * taxonomy and tags; only valid/active values are accepted — inactive or
 * unknown ids are rejected, never silently dropped).
 *
 * Runs inside the editable gate (draft | changes_requested) like every
 * content change (CAT-001) and records a version snapshot (CAT-008).
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE AND product ownership (IDOR).
 *
 * @covers CAT-001 CAT-003 CAT-008
 */
final class AssignProductTaxonomy
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly TaxonomyRepositoryInterface $taxonomy,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param list<int> $categoryIds
     * @param list<int> $tagIds
     *
     * @throws AuthorizationDeniedException missing permission or not owner
     * @throws ProductNotFound             unknown product id
     * @throws ProductNotEditable          product not editable
     * @throws InvalidTaxonomyValue        inactive/unknown category or tag ids
     */
    public function handle(ActorContext $actor, int $productId, array $categoryIds, array $tagIds): Product
    {
        $authorizer = Authorizer::forActor($actor);
        $authorizer->requirePermission(Permissions::CATALOG_PRODUCTS_MANAGE);

        $product = $this->products->findById($productId);

        if ($product === null) {
            throw ProductNotFound::forId($productId);
        }

        $authorizer->requireOwnership($product->creatorId);

        if (! $product->isEditable()) {
            throw ProductNotEditable::inState($product->status);
        }

        // CAT-003: only valid/active values may be mapped onto a product.
        $validCategoryIds = $this->taxonomy->activeIds(TaxonomyType::CATEGORY, $categoryIds);

        if ($validCategoryIds !== array_values(array_unique($categoryIds))) {
            throw InvalidTaxonomyValue::inactiveOrUnknown(TaxonomyType::CATEGORY, array_diff($categoryIds, $validCategoryIds));
        }

        $validTagIds = $this->taxonomy->activeIds(TaxonomyType::TAG, $tagIds);

        if ($validTagIds !== array_values(array_unique($tagIds))) {
            throw InvalidTaxonomyValue::inactiveOrUnknown(TaxonomyType::TAG, array_diff($tagIds, $validTagIds));
        }

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($product, $productId, $validCategoryIds, $validTagIds, $actor) {
            $this->taxonomy->assignToProduct($productId, $validCategoryIds, $validTagIds);

            $final = $this->versions->recordChange(
                $product,
                'taxonomy updated',
                null,
                $actor->userId,
            );

            $this->audit->record(
                'catalog.product_taxonomy_assigned',
                'product',
                $productId,
                [
                    'creator_id'   => $product->creatorId,
                    'categories'   => $validCategoryIds,
                    'tags'         => $validTagIds,
                    'correlation_id' => $actor->correlationId,
                ],
            );


            return $final;
            },
        );

            // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_PRODUCTS);


        return $final;
    }
}
