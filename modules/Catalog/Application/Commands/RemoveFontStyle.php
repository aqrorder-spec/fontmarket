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
use Modules\Catalog\Domain\Contracts\FontStyleRepositoryInterface;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Exceptions\FontStyleNotFound;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;

/**
 * Remove a style from the family (CAT-002 style management; editable gate
 * applies). The style row is deleted from the current configuration —
 * the removal itself stays traceable through the product_versions snapshot
 * of that change (CAT-008), which captures the style list BEFORE removal
 * on the previous version rows.
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE AND product ownership (IDOR).
 *
 * @covers CAT-002 CAT-008
 */
final class RemoveFontStyle
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontStyleRepositoryInterface $styles,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing permission or not owner
     * @throws ProductNotFound             unknown product id
     * @throws ProductNotEditable           product not editable
     * @throws FontStyleNotFound           style unknown or not in this family
     */
    public function handle(ActorContext $actor, int $productId, int $styleId): Product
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

        $style = $this->styles->findById($styleId);

        if ($style === null || $style->fontFamilyId !== $product->fontFamilyId) {
            throw FontStyleNotFound::notInFamily($styleId, $product->fontFamilyId);
        }

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'font_styles#' . $styleId,
            function () use ($styleId, $style, $product, $productId, $actor) {
            $this->styles->remove($styleId);

            $final = $this->versions->recordChange(
                $product,
                sprintf('font style removed: %s', $style->name),
                null,
                $actor->userId,
            );

            $this->audit->record(
                'catalog.font_style_removed',
                'font_style',
                $styleId,
                [
                    'product_id'    => $productId,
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
}
