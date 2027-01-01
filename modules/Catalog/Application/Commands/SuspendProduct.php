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
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Events\ProductSuspended;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Suspend a published product (CAT-007/PRD §6.3: published → suspended "oleh
 * moderator/admin"). Suspended products disappear from the public catalog
 * (REA-MAP invariant 1) and re-enter the moderation queue.
 *
 * A reason is REQUIRED (PRD §6.3 note: actor, current state, reason — a
 * suspension without explanation is not a valid moderation act); it is
 * stored on the product_versions history row and audited.
 *
 * Authorization: MODERATION_PRODUCTS_SUSPEND (moderator/admin per the
 * permission matrix; creators cannot suspend their own published product
 * through this path).
 *
 * PM-RIDER-03 (PM3-CAT-03): the public-visibility transition now emits
 * ProductSuspended through the transactional outbox inside the SAME
 * transaction (the PublishProduct recipe) — a future indexed engine
 * (DEC-018, owner-side) has its un-publish trigger; the reason text
 * stays in the history row + audit, never in the payload.
 *
 * @covers CAT-007 CAT-008
 */
final class SuspendProduct
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly RecordProductVersion $versions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing MODERATION_PRODUCTS_SUSPEND
     * @throws ProductNotFound             unknown product id
     * @throws InvalidProductState         not published, or reason empty
     */
    public function handle(ActorContext $actor, int $productId, string $reason): Product
    {
        if (trim($reason) === '') {
            throw InvalidProductState::reasonRequired('suspend');
        }

        Authorizer::forActor($actor)->requirePermission(Permissions::MODERATION_PRODUCTS_SUSPEND);

        $product = $this->products->findById($productId);

        if ($product === null) {
            throw ProductNotFound::forId($productId);
        }

        try {
            TransitionGuard::assert(
                $product->statusValue(),
                ProductStatus::SUSPENDED->value,
                ProductStatus::TRANSITIONS,
                'products#' . $productId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidProductState::fromTransitionFailure($exception);
        }

        $suspended = $product->withStatus(ProductStatus::SUSPENDED);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($suspended, $reason, $actor, $productId, $product) {
            $final = $this->versions->recordChange(
                $suspended,
                'suspended by moderation',
                $reason,
                $actor->userId,
            );

            // PM-RIDER-03 (PM3-CAT-03): the un-publish event shares the
            // suspension transaction (invariant 15).
            $this->outbox->append(new ProductSuspended(
                (int) ($final->id ?? 0),
                $final->creatorId,
                $final->version,
            ));

            $this->audit->record(
                'catalog.product_suspended',
                'product',
                $productId,
                [
                    'from'           => $product->statusValue(),
                    'to'             => ProductStatus::SUSPENDED->value,
                    'suspended_by'   => $actor->userId,
                    'creator_id'     => $product->creatorId,
                    'version'        => $final->version,
                    'correlation_id' => $actor->correlationId,
                    'reason_present' => true,
                ],
            );


            return $final;
            },
        );

            // CAT-001 residual (wave 4): published → suspended is a public
            // visibility transition exactly like archive/resolve — the
            // suspension must bump the public namespaces AFTER the commit
            // (a rollback never drops a live entry), or the suspended
            // product keeps serving from cache up to the 300 s TTL
            // ceiling (the pre-wave-4 miss the audit flagged).
            CacheAside::invalidate(CacheNamespaces::CATALOG_PRODUCTS, CacheNamespaces::CATALOG_COLLECTIONS);


        return $final;
    }
}
