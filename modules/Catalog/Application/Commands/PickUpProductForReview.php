<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Tx\AtomicTransaction;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Pick a submitted product up for review (CAT-007 machine:
 * submitted → under_review).
 *
 * Part of the moderation surface: the reviewer who picks the submission
 * up becomes the decision context for it. Optional note is stored on the
 * product_versions history row (PRD §6.3 note).
 *
 * Authorization: MODERATION_PRODUCTS_DECIDE (moderator/admin).
 *
 * Phase-6 invalidation strategy (PRD §15.2): NONE — the moderation
 * pickup changes nothing on any public seam.
 *
 * @covers CAT-007 CAT-008
 */
final class PickUpProductForReview
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly RecordProductVersion $versions,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing MODERATION_PRODUCTS_DECIDE
     * @throws ProductNotFound             unknown product id
     * @throws InvalidProductState         product not in submitted state
     */
    public function handle(ActorContext $actor, int $productId, string $note = ''): Product
    {
        Authorizer::forActor($actor)->requirePermission(Permissions::MODERATION_PRODUCTS_DECIDE);

        $product = $this->products->findById($productId);

        if ($product === null) {
            throw ProductNotFound::forId($productId);
        }

        try {
            TransitionGuard::assert(
                $product->statusValue(),
                ProductStatus::UNDER_REVIEW->value,
                ProductStatus::TRANSITIONS,
                'products#' . $productId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidProductState::fromTransitionFailure($exception);
        }

        $inReview = $product->withStatus(ProductStatus::UNDER_REVIEW);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($inReview, $note, $actor, $productId, $product) {
            $final = $this->versions->recordChange(
                $inReview,
                'picked up for review',
                $note !== '' ? $note : null,
                $actor->userId,
            );

            $this->audit->record(
                'catalog.product_review_picked_up',
                'product',
                $productId,
                [
                    'from'           => $product->statusValue(),
                    'to'             => ProductStatus::UNDER_REVIEW->value,
                    'picked_up_by'   => $actor->userId,
                    'creator_id'     => $product->creatorId,
                    'version'        => $final->version,
                    'correlation_id' => $actor->correlationId,
                    'note_present'   => $note !== '',
                ],
            );


            return $final;
            },
        );


        return $final;
    }
}
