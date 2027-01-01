<?php

declare(strict_types=1);

namespace Modules\Catalog\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Cache\CacheAside;
use Common\Cache\CacheNamespaces;
use Common\Tx\AtomicTransaction;
use Common\Contracts\AuditWriterInterface;
use Common\Contracts\OutboxInterface;
use Common\State\InvalidTransitionException;
use Common\State\TransitionGuard;
use Common\Time\Clock;
use Modules\Catalog\Domain\Contracts\ProductRepositoryInterface;
use Modules\Catalog\Domain\Entities\Product;
use Modules\Catalog\Domain\Enums\ProductStatus;
use Modules\Catalog\Domain\Events\ProductArchived;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Archive a published product (CAT-007 machine tail: published → archived;
 * terminal — the product leaves the public catalog permanently).
 *
 * RECORDED DECISION (PRD-silent on who archives): the owning creator
 * retires their own product (CATALOG_PRODUCTS_MANAGE + ownership), the
 * same authority that publishes it. Flagged NEEDS_REVIEW for PO
 * ratification (a moderation-side archive is the alternative).
 *
 * Sets archived_at (governance stamp), records the version snapshot,
 * audits the action. PM-RIDER-03 (PM3-CAT-03): the terminal transition
 * now emits ProductArchived through the transactional outbox inside the
 * SAME transaction (the PublishProduct recipe) — a future indexed engine
 * (DEC-018, owner-side) has its terminal un-publish trigger; the note
 * text stays in the history row + audit, never in the payload.
 *
 * @covers CAT-007 CAT-008
 */
final class ArchiveProduct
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
     * @throws InvalidProductState         product not published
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
                ProductStatus::ARCHIVED->value,
                ProductStatus::TRANSITIONS,
                'products#' . $productId,
            );
        } catch (InvalidTransitionException $exception) {
            throw InvalidProductState::fromTransitionFailure($exception);
        }

        $archived = $product->withStatus(
            ProductStatus::ARCHIVED,
            archivedAt: $this->clock->nowString(),
        );

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($archived, $note, $actor, $productId, $product) {
                $final = $this->versions->recordChange(
                    $archived,
                    'archived',
                    $note !== '' ? $note : null,
                    $actor->userId,
                );

                // PM-RIDER-03 (PM3-CAT-03): the terminal un-publish event
                // shares the archival transaction (invariant 15).
                $this->outbox->append(new ProductArchived(
                    (int) ($final->id ?? 0),
                    $final->creatorId,
                    $final->version,
                    $final->archivedAt,
                ));

                $this->audit->record(
                    'catalog.product_archived',
                    'product',
                    $productId,
                    [
                        'creator_id'    => $product->creatorId,
                        'archived_at'   => $final->archivedAt,
                        'version'       => $final->version,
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
