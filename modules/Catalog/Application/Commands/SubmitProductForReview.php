<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Tx\AtomicTransaction;
use Common\Contracts\OutboxInterface;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Events\ProductSubmittedForReview;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Submit a product for moderation review (CAT-007: draft → submitted; the
 * moderation workflow starts here).
 *
 * The machine also allows resubmission from changes_requested (creator
 * finished the requested rework → submitted again). Both edges are
 * validated by TransitionGuard with the explicit allowed-map; the
 * transition reason/note is stored on the product_versions history row
 * (PRD §6.3 note).
 *
 * Price is NOT gated here: the PRD ties no submission precondition to
 * pricing (CAT-006 snapshot discipline happens at checkout; Cart/Checkout
 * own purchasability validation — CHK-001). Recorded as a decision.
 *
 * Emits ProductSubmittedForReview through the transactional outbox inside
 * the SAME transaction as the state change (invariant 15, PRD §8.4).
 *
 * Authorization: CATALOG_PRODUCTS_MANAGE AND product ownership (IDOR).
 *
 * Phase-6 invalidation strategy (PRD §15.2): NONE — the transition
 * draft→under_review changes nothing on any public seam.
 *
 * @covers CAT-001 CAT-007 CAT-008
 */
final class SubmitProductForReview
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly RecordProductVersion $versions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing permission or not owner
     * @throws ProductNotFound             unknown product id
     * @throws InvalidProductState         illegal transition from current state
     */
    public function handle(ActorContext $actor, int $productId, string $note = ''): Product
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
                ProductStatus::SUBMITTED->value,
                ProductStatus::TRANSITIONS,
                'products#' . $productId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidProductState::fromTransitionFailure($exception);
        }

        $submitted = $product->withStatus(ProductStatus::SUBMITTED);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($submitted, $note, $actor, $productId, $product) {
            $final = $this->versions->recordChange(
                $submitted,
                'submitted for review',
                $note !== '' ? $note : null,
                $actor->userId,
            );

            // Outbox event + audit share the submission transaction (invariant 15).
            $this->outbox->append(new ProductSubmittedForReview(
                (int) ($final->id ?? 0),
                $final->creatorId,
                $final->version,
            ));

            $this->audit->record(
                'catalog.product_submitted',
                'product',
                $productId,
                [
                    'from'           => $product->statusValue(),
                    'to'             => ProductStatus::SUBMITTED->value,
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
