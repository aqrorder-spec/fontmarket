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
use Modules\Catalog\Domain\Events\ProductSuspensionResolved;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Resolve a suspension (PRD §6.3: suspended → under_review | published —
 * "hanya oleh role yang diizinkan", i.e. authorized roles only).
 *
 * Permission binding follows docs/permission-matrix.md, where
 * moderation.products.suspend is documented for "suspend/restore" — the
 * same MODERATION_PRODUCTS_SUSPEND grant authorizes both directions, so
 * restore stays in moderator/admin hands.
 *
 * A reason is REQUIRED (the resolution is a moderation decision); it is
 * stored on the product_versions history row and audited.
 *
 * PM-RIDER-03 (PM3-CAT-03): the public-visibility transition now emits
 * ProductSuspensionResolved through the transactional outbox inside the
 * SAME transaction (the PublishProduct recipe) — the 'to' field
 * discriminates the under_review from the published target for a future
 * indexed engine (DEC-018, owner-side).
 *
 * @covers CAT-007 CAT-008
 */
final class ResolveSuspension
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly RecordProductVersion $versions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param ProductStatus::UNDER_REVIEW|ProductStatus::PUBLISHED $to
     *
     * @throws AuthorizationDeniedException missing MODERATION_PRODUCTS_SUSPEND
     * @throws ProductNotFound             unknown product id
     * @throws InvalidProductState         not suspended, bad target, or reason empty
     */
    public function handle(ActorContext $actor, int $productId, ProductStatus $to, string $reason): Product
    {
        if (! in_array($to->value, ProductStatus::suspensionTargets(), true)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a suspension resolution target.', $to->value));
        }

        if (trim($reason) === '') {
            throw InvalidProductState::reasonRequired('suspension resolution');
        }

        Authorizer::forActor($actor)->requirePermission(Permissions::MODERATION_PRODUCTS_SUSPEND);

        $product = $this->products->findById($productId);

        if ($product === null) {
            throw ProductNotFound::forId($productId);
        }

        try {
            TransitionGuard::assert(
                $product->statusValue(),
                $to->value,
                ProductStatus::TRANSITIONS,
                'products#' . $productId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidProductState::fromTransitionFailure($exception);
        }

        $resolved = $product->withStatus($to);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($resolved, $to, $reason, $actor, $productId, $product) {
            $final = $this->versions->recordChange(
                $resolved,
                sprintf('suspension resolved: %s', $to->value),
                $reason,
                $actor->userId,
            );

            // PM-RIDER-03 (PM3-CAT-03): the resolution event shares the
            // transition transaction (invariant 15).
            $this->outbox->append(new ProductSuspensionResolved(
                (int) ($final->id ?? 0),
                $final->creatorId,
                $final->version,
                $to->value,
            ));

            $this->audit->record(
                'catalog.product_suspension_resolved',
                'product',
                $productId,
                [
                    'from'           => ProductStatus::SUSPENDED->value,
                    'to'             => $to->value,
                    'resolved_by'    => $actor->userId,
                    'creator_id'     => $product->creatorId,
                    'version'        => $final->version,
                    'correlation_id' => $actor->correlationId,
                    'reason_present' => true,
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
