<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Domain\Exceptions\ReviewNotFound;

/**
 * Moderate a review (PRD §6.11 ENG; ADR-0026 §5).
 *
 * Moderator-only (engagement.reviews.moderate — the Admin authorization
 * pattern, no parallel RBAC). The TransitionGuard-validated state
 * machine (pending -> approved/rejected, approved -> suspended,
 * suspended -> approved) is enforced by the entity; rejection and
 * suspension REQUIRE a reason. The decision persists the transition
 * (actor, timestamp, reason, old status, new status) and writes an
 * audit event. The source review row is NEVER deleted — moderation
 * evidence is preserved.
 *
 * @covers ENG-002
 */
final class ModerateReview
{
    public function __construct(
        private readonly ReviewRepositoryInterface $reviews,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing engagement.reviews.moderate
     * @throws ReviewNotFound               review id does not exist
     * @throws \Common\State\InvalidTransitionException illegal state transition
     * @throws \InvalidArgumentException    missing reason for reject/suspend
     */
    public function handle(
        ActorContext $actor,
        int $reviewId,
        ReviewStatus $targetStatus,
        string $reason,
    ): void {
        Authorizer::forActor($actor)->requirePermission(Permissions::ENGAGEMENT_REVIEWS_MODERATE);

        $review = $this->reviews->find($reviewId);

        if ($review === null) {
            throw ReviewNotFound::forId($reviewId);
        }

        $oldStatus = $review->status;

        // Entity: legal transition + reason floor + immutable evidence.
        $moderated = $review->moderate($targetStatus, $reason, (int) $actor->userId, $this->clock->nowString());

        $db = db_connect();
        $db->transBegin();

        try {
            $this->reviews->updateModeration($moderated);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('reviews moderation update failed inside the decision transaction.');
            }

            $this->audit->record(
                'engagement.review_moderated',
                'review',
                $reviewId,
                [
                    'product_id'     => $review->productId,
                    'buyer_id'       => $review->buyerId,
                    'from_status'    => $oldStatus->value,
                    'to_status'      => $targetStatus->value,
                    'reason'         => $moderated->moderationReason,
                    'moderator_id'   => $actor->userId,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            $db->transCommit();
        } catch (\Throwable $failure) {
            $db->transRollback();
            throw $failure;
        }
    }
}
