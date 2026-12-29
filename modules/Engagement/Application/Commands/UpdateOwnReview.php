<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Contracts\AuditWriterInterface;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Exceptions\InvalidReviewStatus;
use Modules\Engagement\Domain\Exceptions\ReviewNotFound;

/**
 * Owner edit of a pending review (PRD §6.11 ENG; ADR-0026 §5).
 *
 * Ownership is verified server-side against the review row (IDOR); the
 * edit window is the entity's own rule (only a pending review is
 * editable — an approved review is a published record, and
 * rejected/suspended reviews are closed moderation evidence). Product
 * id, buyer id and moderation state are structurally unchangeable:
 * they are not parameters of this use case at all.
 *
 * The content update + audit run in one transaction.
 *
 * @covers ENG-002
 */
final class UpdateOwnReview
{
    public function __construct(
        private readonly ReviewRepositoryInterface $reviews,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor is a guest or not the review owner
     * @throws ReviewNotFound               review id does not exist
     * @throws \Modules\Engagement\Domain\Exceptions\InvalidReviewStatus review is not in the owner-edit window
     * @throws \InvalidArgumentException    rating/content shape invalid
     *
     * @return int the reviewed product id (presentation redirect target)
     */
    public function handle(
        ActorContext $actor,
        int $reviewId,
        int $rating,
        ?string $title,
        string $body,
    ): int {
        if ($actor->isGuest()) {
            throw AuthorizationDeniedException::forResource($actor);
        }

        $review = $this->reviews->find($reviewId);

        if ($review === null) {
            throw ReviewNotFound::forId($reviewId);
        }

        // Object-level ownership floor (RBAC-REQ-04) — the actor must BE
        // the review's buyer; ownership never arrives from the request.
        Authorizer::forActor($actor)->requireOwnership($review->buyerId);

        // Entity edit window (throws when non-editable) — transitions the
        // immutable instance, content fields only.
        $updated = $review->updateContent($rating, $title, $body);

        $db = db_connect();
        $db->transBegin();

        try {
            $written = $this->reviews->updateContent($updated, $review->status);

            // PM4-ENG-01 (PM-AUD-04): the predicate refused the write — the
            // review left the pending window (or was deleted) since the read.
            // An identical re-save is the one benign zero (MySQL answers 0
            // for a matched-but-unchanged row).
            if (! $written && $review->toContentUpdateRow() !== $updated->toContentUpdateRow()) {
                throw InvalidReviewStatus::concurrentlyModified((int) $review->id, $review->status->value);
            }

            if ($db->transStatus() === false) {
                throw new \RuntimeException('reviews content update failed inside the edit transaction.');
            }

            $this->audit->record(
                'engagement.review_updated',
                'review',
                $reviewId,
                [
                    'product_id'     => $review->productId,
                    'buyer_id'       => $review->buyerId,
                    'rating'         => $updated->rating,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            $db->transCommit();

            return $review->productId;
        } catch (\Throwable $failure) {
            $db->transRollback();
            throw $failure;
        }
    }
}
