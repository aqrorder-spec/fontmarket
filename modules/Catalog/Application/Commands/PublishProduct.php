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
use Common\Contracts\OutboxInterface;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Events\ProductPublished;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Publish an approved product (CAT-007: approved → published — the only
 * publicly eligible status, REA-MAP invariant 1).
 *
 * RECORDED DECISION (PRD-silent on WHO publishes): the owning creator
 * publishes their approved product (CATALOG_PRODUCTS_MANAGE + ownership).
 * Moderation does not publish — its surface ends at approve/reject/
 * changes-requested. Flagged NEEDS_REVIEW for PO ratification.
 *
 * Sets published_at (governance stamp, PRD §6.3 attribute list), records
 * the version snapshot, and emits ProductPublished through the
 * transactional outbox inside the SAME transaction (invariant 15; future
 * Search module subscribes for published-only indexing — SRC-001).
 *
 * @covers CAT-007 CAT-008
 */
final class PublishProduct
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly RecordProductVersion $versions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing permission or not owner
     * @throws ProductNotFound             unknown product id
     * @throws InvalidProductState         product not in approved state
     */
    public function handle(ActorContext $actor, int $productId): Product
    {
        $authorizer = Authorizer::forActor($actor);
        $authorizer->requirePermission(Permissions::CATALOG_PRODUCTS_MANAGE);

        $product = $this->products->findById($productId);

        if ($product === null) {
            throw ProductNotFound::forId($productId);
        }

        $authorizer->requireOwnership($product->creatorId);

        try {
            TransitionGuard::assert(
                $product->statusValue(),
                ProductStatus::PUBLISHED->value,
                ProductStatus::TRANSITIONS,
                'products#' . $productId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidProductState::fromTransitionFailure($exception);
        }

        $published = $product->withStatus(
            ProductStatus::PUBLISHED,
            publishedAt: $this->clock->nowString(),
        );

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($published, $actor, $productId, $product) {
            $final = $this->versions->recordChange(
                $published,
                'published',
                null,
                $actor->userId,
            );

            // Outbox event shares the publish transaction (invariant 15).
            $this->outbox->append(new ProductPublished(
                (int) ($final->id ?? 0),
                $final->creatorId,
                $final->version,
            ));

            $this->audit->record(
                'catalog.product_published',
                'product',
                $productId,
                [
                    'creator_id'     => $product->creatorId,
                    'published_at'   => $final->publishedAt,
                    'version'        => $final->version,
                    'correlation_id' => $actor->correlationId,
                ],
            );


            return $final;
            },
        );

            // Phase-6 cache-aside: bump the namespaces version(s) (PRD §15.2)
            // AFTER commit — a rollback must never drop a live entry.
            CacheAside::invalidate(CacheNamespaces::CATALOG_PRODUCTS, CacheNamespaces::CATALOG_COLLECTIONS);


        return $final;
    }
}
