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
use Modules\Catalog\Domain\Events\ProductApproved;
use Modules\Catalog\Domain\Events\ProductRejected;
use Modules\Catalog\Domain\Exceptions\InvalidProductState;
use Modules\Catalog\Domain\Exceptions\ProductNotFound;

/**
 * Moderation decision on a product under review (CAT-007: approve / reject
 * / request changes). Only the under_review → {approved, rejected,
 * changes_requested} edges of the machine are decision edges; everything
 * else is rejected by the guard.
 *
 * Reason discipline (PRD §6.3 note: actor, current state, reason):
 *   - reject and changes_requested REQUIRE a reason (the creator must be
 *     told what to fix);
 *   - approve may carry an optional note.
 * The reason is stored on the product_versions history row.
 *
 * Emits ProductApproved / ProductRejected through the transactional outbox
 * inside the SAME transaction as the decision (invariant 15; future
 * Search/Analytics/Notification consumers — PRD §8.4). §6.12 analytics
 * names reachable: moderation.product_approved / moderation.product_rejected
 * (AnalyticsRules::NAME_MAP). changes_requested deliberately emits NO
 * domain event — the PRD §6.12 minimum set has no name for it.
 *
 * Authorization: MODERATION_PRODUCTS_DECIDE (moderator/admin per the
 * permission matrix). Ownership is deliberately NOT required: moderation
 * is exactly the reviewer's cross-owner write path.
 *
 * @covers CAT-007 CAT-008
 */
final class DecideProduct
{
    public function __construct(
        private readonly ProductRepositoryInterface $products,
        private readonly RecordProductVersion $versions,
        private readonly OutboxInterface $outbox,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @param ProductStatus::APPROVED|ProductStatus::REJECTED|ProductStatus::CHANGES_REQUESTED $to
     *
     * @throws AuthorizationDeniedException missing MODERATION_PRODUCTS_DECIDE
     * @throws ProductNotFound             unknown product id
     * @throws InvalidProductState          illegal transition or missing reason
     */
    public function handle(ActorContext $actor, int $productId, ProductStatus $to, string $reason = ''): Product
    {
        if (! in_array($to->value, ProductStatus::moderationTargets(), true)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a moderation decision target.', $to->value));
        }

        Authorizer::forActor($actor)->requirePermission(Permissions::MODERATION_PRODUCTS_DECIDE);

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

        if ($reason === '' && in_array($to->value, [ProductStatus::REJECTED->value, ProductStatus::CHANGES_REQUESTED->value], true)) {
            throw InvalidProductState::reasonRequired($to->value . ' decision');
        }

        $decided = $product->withStatus($to);

        // PM-RIDER-02 (PM3-CAT-08): the effects run inside the
        // AtomicTransaction kernel — a silently failed statement can never
        // commit through the bare primitive.
        $final = AtomicTransaction::run(
            'products#' . $productId,
            function () use ($decided, $to, $reason, $actor, $productId, $product) {
            $final = $this->versions->recordChange(
                $decided,
                sprintf('moderation decision: %s', $to->value),
                $reason !== '' ? $reason : null,
                $actor->userId,
            );

            if ($to === ProductStatus::APPROVED) {
                // Outbox event shares the decision transaction (invariant 15).
                $this->outbox->append(new ProductApproved(
                    (int) ($final->id ?? 0),
                    $final->creatorId,
                    $final->version,
                ));
            }

            if ($to === ProductStatus::REJECTED) {
                // Outbox event shares the decision transaction (invariant 15).
                // §6.12 minimum name moderation.product_rejected.
                $this->outbox->append(new ProductRejected(
                    (int) ($final->id ?? 0),
                    $final->creatorId,
                    $final->version,
                    $reason !== '' ? $reason : null,
                ));
            }

            $this->audit->record(
                'catalog.product_decided',
                'product',
                $productId,
                [
                    'from'           => $product->statusValue(),
                    'to'             => $to->value,
                    'decided_by'     => $actor->userId,
                    'creator_id'     => $product->creatorId,
                    'version'        => $final->version,
                    'correlation_id' => $actor->correlationId,
                    'reason_present' => $reason !== '',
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
