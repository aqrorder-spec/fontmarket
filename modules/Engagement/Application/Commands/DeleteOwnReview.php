<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Exceptions\InvalidReviewStatus;
use Modules\Engagement\Domain\Exceptions\ReviewNotFound;

/**
 * Owner soft-delete of a review (PRD §6.11 ENG; ADR-0026 §5).
 *
 * Owner-only (IDOR floor against the row). Deletion is SOFT: the row
 * and its moderation evidence are preserved (deleted_at marker) and the
 * review disappears from every public query. The moderation state is
 * untouched — a moderator still sees the historical record.
 *
 * @covers ENG-002
 */
final class DeleteOwnReview
{
    public function __construct(
        private readonly ReviewRepositoryInterface $reviews,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor is a guest or not the review owner
     * @throws ReviewNotFound               review id does not exist (or already deleted)
     *
     * @return int the reviewed product id (presentation redirect target)
     */
    public function handle(ActorContext $actor, int $reviewId): int
    {
        if ($actor->isGuest()) {
            throw AuthorizationDeniedException::forResource($actor);
        }

        $review = $this->reviews->find($reviewId);

        if ($review === null) {
            throw ReviewNotFound::forId($reviewId);
        }

        Authorizer::forActor($actor)->requireOwnership($review->buyerId);

        $deleted = $review->softDelete($this->clock->nowString());

        $db = db_connect();
        $db->transBegin();

        try {
            if (! $this->reviews->markDeleted($reviewId, (string) $deleted->deletedAt)) {
                // PM4-ENG-01 (PM-AUD-04): the row was deleted between the read
                // and the write — nothing lands twice.
                throw InvalidReviewStatus::concurrentlyModified($reviewId, $review->status->value);
            }

            if ($db->transStatus() === false) {
                throw new \RuntimeException('reviews soft-delete failed inside the delete transaction.');
            }

            $this->audit->record(
                'engagement.review_deleted',
                'review',
                $reviewId,
                [
                    'product_id'     => $review->productId,
                    'buyer_id'       => $review->buyerId,
                    'prior_status'   => $review->status->value,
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
