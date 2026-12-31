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
use Modules\Catalog\Domain\Contracts\FontFamilyRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;

/**
 * Edit a draft (or changes_requested) product's identity and descriptions
 * (CAT-001: creator can create, change, and save drafts).
 *
 * Edit gate: content edits are only allowed while the product is editable
 * (draft | changes_requested) — the PRD defines no post-publish edit path
 * and none is invented (ProductNotEditable; see CAT-008 NEEDS_REVIEW note).
 * Family identity (family_name/foundry) is edited together with the
 * product fields — the family row is part of the same aggregate.
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE AND ownership of the product
 * (IDOR guard — creator mutates only own resources, invariant 2).
 *
 * @covers CAT-001
 */
final class UpdateProduct
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontFamilyRepositoryInterface $families,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param array{
     *     displayName: string,
     *     familyName: string,
     *     foundry?: string|null,
     *     shortDescription?: string|null,
     *     fullDescription?: string|null,
     *     designStory?: string|null,
     *     usageNotes?: string|null,
     * } $input
     *
     * @throws AuthorizationDeniedException missing permission or not owner (IDOR)
     * @throws ProductNotFound             unknown product id
     * @throws ProductNotEditable          product not in draft/changes_requested
     * @throws \InvalidArgumentException   invalid field values
     */
    public function handle(ActorContext $actor, int $productId, array $input): Product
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

        $family = $this->families->findById($product->fontFamilyId);

        $updated = $product->withDetails(
            displayName: (string) ($input['displayName'] ?? ''),
            shortDescription: $this->nullable($input['shortDescription'] ?? null),
            fullDescription: $this->nullable($input['fullDescription'] ?? null),
            designStory: $this->nullable($input['designStory'] ?? null),
            usageNotes: $this->nullable($input['usageNotes'] ?? null),
        );

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($family, $input, $updated, $actor, $productId, $product) {
            if ($family !== null) {
                $this->families->update($family->withDetails(
                    familyName: (string) ($input['familyName'] ?? $family->familyName),
                    foundry: $this->nullable($input['foundry'] ?? $family->foundry),
                ));
            }

            $final = $this->versions->recordChange(
                $updated,
                'product details updated',
                null,
                $actor->userId,
            );

            $this->audit->record(
                'catalog.product_updated',
                'product',
                $productId,
                [
                    'creator_id'    => $product->creatorId,
                    'version'       => $final->version,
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

    private function nullable(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
