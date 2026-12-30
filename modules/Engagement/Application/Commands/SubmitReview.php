<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Contracts\AuditWriterInterface;
use Modules\Engagement\Application\Contracts\ReviewEligibilityQueryInterface;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Exceptions\DuplicateReview;
use Modules\Engagement\Domain\Exceptions\ReviewNotEligible;

/**
 * Submit a buyer review (PRD §6.11 ENG; ADR-0026).
 *
 * Fixed execution order (instruction §4.3 — each step refuses loudly,
 * never silently):
 *   1. validate the actor (authenticated buyer; buyerId comes from the
 *      actor, never a client field);
 *   2. verified-purchase eligibility through the License entitlement
 *      seam (an ACTIVE entitlement only exists after issuance on a paid
 *      order — pending/failed payments and cart contents never
 *      qualify);
 *   3. duplicate policy (one review per buyer/product, ADR-0026 §4 —
 *      advisory pre-check);
 *   4. entity construction (rating shape floor);
 *   5. persistence + audit INSIDE one transaction (atomic);
 *   6. return the review id.
 *
 * Unique-constraint races (two concurrent submissions by the same buyer
 * for the same product) are translated to the DuplicateReview domain
 * conflict — the command never depends exclusively on the pre-insert
 * lookup.
 *
 * @covers ENG-001
 */
final class SubmitReview
{
    public function __construct(
        private readonly ReviewRepositoryInterface $reviews,
        private readonly ReviewEligibilityQueryInterface $eligibility,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor is a guest
     * @throws ReviewNotEligible            no ACTIVE entitlement for the product
     * @throws DuplicateReview              buyer already reviewed this product
     * @throws \InvalidArgumentException    rating/content shape invalid
     *
     * @return int created review id
     */
    public function handle(
        ActorContext $actor,
        int $productId,
        int $rating,
        ?string $title,
        string $body,
    ): int {
        // (1) Actor floor: buyerId is the authenticated actor, never input.
        if ($actor->isGuest()) {
            throw AuthorizationDeniedException::forResource($actor);
        }

        $buyerId = (int) $actor->userId;

        // PM-RIDER-01 (PM-AUD-04 PM4-ENG-02): the entity floor runs FIRST —
        // shape is validated before ANY query (an invalid rating no longer
        // costs a License read and no longer answers the eligibility
        // refusal, which confused the operator; the bounds are unchanged).
        // (4) Entity floor (rating 1..5, bounded content).
        $review = Review::submit($productId, $buyerId, $rating, $title, $body);

        // (2) Verified-purchase floor (License seam — no client claims).
        $eligible = $this->eligibility->check($buyerId, $productId);

        if (! $eligible->eligible) {
            throw ReviewNotEligible::noActiveEntitlement($buyerId, $productId);
        }

        // (3) Duplicate policy (advisory; the UNIQUE constraint is the floor).
        if ($this->reviews->findByBuyerProduct($buyerId, $productId) !== null) {
            throw DuplicateReview::forBuyerProduct($buyerId, $productId);
        }

        // (5) Atomic insert + audit (transBegin/commit/rollback pattern).
        $db = db_connect();
        $db->transBegin();

        try {
            $stored = $this->reviews->insert($review);

            if ($db->transStatus() === false) {
                // Silent-failure check: a flagged transaction (e.g. the
                // UNIQUE race) must never be committed.
                throw new \RuntimeException('reviews insert failed inside the submission transaction.');
            }

            $this->audit->record(
                'engagement.review_submitted',
                'review',
                (int) $stored->id,
                [
                    'product_id'     => $productId,
                    'buyer_id'       => $buyerId,
                    'rating'         => $stored->rating,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            $db->transCommit();

            return (int) $stored->id;
        } catch (\Throwable $failure) {
            $db->transRollback();

            // Race translation: the advisory pre-check lost to a
            // concurrent insert — the committed row now proves the
            // duplicate (ADR-0026 §4 concurrency semantics).
            if ($this->reviews->findByBuyerProduct($buyerId, $productId) !== null) {
                throw DuplicateReview::forBuyerProduct($buyerId, $productId);
            }

            throw $failure;
        }
    }
}
