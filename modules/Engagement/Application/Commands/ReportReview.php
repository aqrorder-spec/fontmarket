<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Contracts\AuditWriterInterface;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Entities\ReviewReport;
use Modules\Engagement\Domain\Exceptions\DuplicateReviewReport;
use Modules\Engagement\Domain\Exceptions\ReviewNotFound;

/**
 * Report a review for moderation (PRD §6.11 ENG; ADR-0026 §6).
 *
 * Fixed logic (instruction §5): the review must exist AND be publicly
 * visible (pending/rejected/suspended/deleted reviews cannot be
 * reported — they are already hidden); the reporter must be
 * authenticated; the reason is normalized/validated by the entity;
 * duplicates (one report per review/reporter) refuse loudly; the report
 * joins the moderation queue (status open) and NEVER auto-suspends the
 * review — resolution is an explicit moderator decision.
 *
 * @covers ENG-003
 */
final class ReportReview
{
    public function __construct(
        private readonly ReviewRepositoryInterface $reviews,
        private readonly ReviewReportRepositoryInterface $reports,
        private readonly AuditWriterInterface $audit,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException actor is a guest
     * @throws ReviewNotFound               review unknown or not publicly visible
     * @throws DuplicateReviewReport        reporter already reported this review
     * @throws \InvalidArgumentException    reason/details shape invalid
     *
     * @return int created report id
     */
    public function handle(
        ActorContext $actor,
        int $reviewId,
        string $reason,
        ?string $details = null,
    ): int {
        // (2) Reporter is authenticated (reporting requires identity —
        // anonymous report flooding is not an approved surface).
        if ($actor->isGuest()) {
            throw AuthorizationDeniedException::forResource($actor);
        }

        // (1) Review exists and is reportable (publicly visible).
        $review = $this->reviews->find($reviewId);

        if ($review === null || ! $review->isVisible()) {
            throw ReviewNotFound::forId($reviewId);
        }

        // (4) Duplicate active-report policy (advisory; UNIQUE is the floor).
        if ($this->reports->findByReviewReporter($reviewId, (int) $actor->userId) !== null) {
            throw DuplicateReviewReport::forReporter((int) $actor->userId, $reviewId);
        }

        // (3) Reason normalization + validation live in the entity.
        $report = ReviewReport::file($reviewId, (int) $actor->userId, $reason, $details);

        $db = db_connect();
        $db->transBegin();

        try {
            // (5) Insert + (6) queue membership (status open) + (7) audit — atomic.
            $stored = $this->reports->insert($report);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('review_reports insert failed inside the report transaction.');
            }

            $this->audit->record(
                'engagement.review_reported',
                'review_report',
                (int) $stored->id,
                [
                    'review_id'      => $reviewId,
                    'reporter_id'    => (int) $actor->userId,
                    'correlation_id' => $actor->correlationId,
                ],
            );

            $db->transCommit();

            return (int) $stored->id;
        } catch (\Throwable $failure) {
            $db->transRollback();

            // Race translation (concurrent report by the same reporter).
            if ($this->reports->findByReviewReporter($reviewId, (int) $actor->userId) !== null) {
                throw DuplicateReviewReport::forReporter((int) $actor->userId, $reviewId);
            }

            throw $failure;
        }
    }
}
