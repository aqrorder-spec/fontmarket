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
use Modules\Catalog\Domain\Entities\FontStyle;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;
use Modules\Catalog\Domain\Exceptions\ProductNotEditable;

/**
 * Append a font style to a family product (CAT-002: products support many
 * styles connected to the family; the new style lands at the end of the
 * display order — sort_order = max + 1).
 *
 * Runs inside the editable gate (draft | changes_requested) and records a
 * version snapshot with the appended style (CAT-008 — styles are part of
 * the product aggregate).
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE AND product ownership (IDOR).
 *
 * @covers CAT-002 CAT-008
 */
final class AddFontStyle
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly FontStyleRepositoryInterface $styles,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param array{
     *     name: string,
     *     weight?: string|null,
     *     width?: string|null,
     *     slant?: string|null,
     *     style?: string|null,
     * } $input
     *
     * @throws AuthorizationDeniedException missing permission or not owner
     * @throws ProductNotFound             unknown product id
     * @throws ProductNotEditable           product not editable
     * @throws \InvalidArgumentException   invalid style values
     *
     * @return int created style id
     */
    public function handle(ActorContext $actor, int $productId, array $input): int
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

        $style = FontStyle::draft(
            fontFamilyId: $product->fontFamilyId,
            name: (string) ($input['name'] ?? ''),
            nextSort: $this->styles->maxSortOrder($product->fontFamilyId) + 1,
            weight: $this->nullable($input['weight'] ?? null),
            width: $this->nullable($input['width'] ?? null),
            slant: $this->nullable($input['slant'] ?? null),
            style: $this->nullable($input['style'] ?? null),
        );

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $styleId = AtomicTransaction::run(
            'font_styles#' . $productId,
            function () use ($style, $product, $productId, $actor) {
            $styleId = $this->styles->insert($style);

            $final = $this->versions->recordChange(
                $product,
                sprintf('font style added: %s', $style->name),
                null,
                $actor->userId,
            );

            $this->audit->record(
                'catalog.font_style_added',
                'font_style',
                $styleId,
                [
                    'product_id'    => $productId,
                    'creator_id'    => $product->creatorId,
                    'version'       => $final->version,
                    'correlation_id' => $actor->correlationId,
                ],
            );


            return $styleId;
            },
        );

            // Phase-6 cache-aside: bump the namespace version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_PRODUCTS);


        return $styleId;
    }

    private function nullable(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : (string) $value;
    }
}
