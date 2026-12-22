<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Commands;

use Common\Authorization\ActorContext;
use Common\Authorization\AuthorizationDeniedException;
use Common\Authorization\Authorizer;
use Common\Authorization\Permissions;
use Common\Contracts\AuditWriterInterface;
use Common\Time\Clock;
use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;
use Modules\Engagement\Domain\Exceptions\ReviewNotFound;

/**
 * Resolve a review report (PRD §6.11 ENG; ADR-0026 §6).
 *
 * Moderator-only (engagement.reviews.moderate). Dismiss leaves the
 * review untouched; confirm records the violation finding. The review
 * STATUS decision is deliberately a separate explicit action
 * (ModerateReview) — confirming a report never auto-suspends the
 * review. Resolved reports are immutable history.
 *
 * @covers ENG-003
 */
final class ModerateReviewReport
{
    public function __construct(
        private readonly ReviewReportRepositoryInterface $reports,
        private readonly AuditWriterInterface $audit,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws AuthorizationDeniedException missing engagement.reviews.moderate
     * @throws ReviewNotFound               report id does not exist
     * @throws \Common\State\InvalidTransitionException report already resolved
     * @throws \InvalidArgumentException    missing resolution reason
     */
    public function handle(
        ActorContext $actor,
        int $reportId,
        ReviewReportStatus $targetStatus,
        string $reason,
    ): void {
        Authorizer::forActor($actor)->requirePermission(Permissions::ENGAGEMENT_REVIEWS_MODERATE);

        $report = $this->reports->find($reportId);

        if ($report === null) {
            throw ReviewNotFound::forId($reportId);
        }

        // Entity: legal transition (open -> dismissed/confirmed) + reason
        // floor + immutable evidence; TransitionGuard violations surface
        // with the 'review_report' context label.
        $resolved = $report->resolve($targetStatus, (int) $actor->userId, $reason, $this->clock->nowString());

        $db = db_connect();
        $db->transBegin();

        try {
            $this->reports->updateResolution($resolved);

            if ($db->transStatus() === false) {
                throw new \RuntimeException('review_reports resolution failed inside the decision transaction.');
            }

            $this->audit->record(
                'engagement.review_report_resolved',
                'review_report',
                $reportId,
                [
                    'review_id'      => $report->reviewId,
                    'reporter_id'    => $report->reporterId,
                    'resolution'     => $targetStatus->value,
                    'reason'         => $resolved->moderationReason,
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
