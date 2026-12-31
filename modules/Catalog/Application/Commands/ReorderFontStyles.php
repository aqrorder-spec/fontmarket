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
 * Reorder the family's styles (CAT-002 acceptance: "urutan tampil dapat
 * diatur" — the display order can be arranged).
 *
 * The ordered id list must reference exactly the family's own styles
 * (no foreign or unknown ids); positions are rewritten 1..n in list order
 * (deterministic renumbering; the old gap-y positions are replaced).
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE AND product ownership (IDOR);
 * editable gate applies (draft | changes_requested).
 *
 * @covers CAT-002 CAT-008
 */
final class ReorderFontStyles
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontStyleRepositoryInterface $styles,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param list<int> $orderedStyleIds style ids in the intended display order
     *
     * @throws AuthorizationDeniedException missing permission or not owner
     * @throws ProductNotFound             unknown product id
     * @throws ProductNotEditable           product not editable
     * @throws FontStyleNotFound           foreign/unknown style id in the list
     */
    public function handle(ActorContext $actor, int $productId, array $orderedStyleIds): Product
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

        $familyStyles = $this->styles->listByFamily($product->fontFamilyId);

        $familyStyleIds = array_map(
            static fn (\Modules\Catalog\Domain\Entities\FontStyle $style): int => (int) ($style->id ?? 0),
            $familyStyles,
        );

        if (count($orderedStyleIds) !== count($familyStyleIds)
            || array_diff($orderedStyleIds, $familyStyleIds) !== []
            || count(array_unique($orderedStyleIds)) !== count($orderedStyleIds)
        ) {
            throw FontStyleNotFound::notInFamily(0, $product->fontFamilyId);
        }

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'font_styles#' . $productId,
            function () use ($orderedStyleIds, $product, $productId, $actor) {
            foreach (array_values($orderedStyleIds) as $position => $styleId) {
                $this->styles->updateSortOrder((int) $styleId, $position + 1);
            }

            $final = $this->versions->recordChange(
                $product,
                'font styles reordered',
                null,
                $actor->userId,
            );

            $this->audit->record(
                'catalog.font_styles_reordered',
                'product',
                $productId,
                [
                    'creator_id'    => $product->creatorId,
                    'style_ids'     => $orderedStyleIds,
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
