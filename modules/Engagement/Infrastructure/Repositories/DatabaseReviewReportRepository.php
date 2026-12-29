<?php

declare(strict_types=1);

namespace Modules\Engagement\Infrastructure\Repositories;

use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Entities\ReviewReport;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;
use Modules\Engagement\Infrastructure\Models\ReviewReportModel;

/**
 * CI4 implementation of the review-report repository (PRD §6.11;
 * ENG-003).
 *
 * The open queue joins `reviews` (explicit columns — the EntitlementQuery
 * cross-module read pattern) so the moderation surface sees the report
 * and its review context in one bounded read. Resolved reports are
 * immutable history: updateResolution is the only write path after
 * insert.
 *
 * @covers ENG-003
 */
final class DatabaseReviewReportRepository implements ReviewReportRepositoryInterface
{
    /** Open-queue projection: report row + the reported review context. */
    private const QUEUE_PROJECTION = 'review_reports.id, review_reports.review_id, review_reports.reporter_id, '
        . 'review_reports.reason, review_reports.details, review_reports.status, review_reports.created_at, '
        . 'reviews.product_id, reviews.rating, reviews.title, reviews.body, reviews.status AS review_status, '
        . 'reviews.deleted_at AS review_deleted_at';

    public function __construct(
        private readonly ReviewReportModel $model,
    ) {
    }

    public function find(int $reportId): ?ReviewReport
    {
        /** @var ReviewReport|null $report entity via model returnType + reconstruct() seam */
        $report = $this->model->find($reportId);

        return $report instanceof ReviewReport ? $report : null;
    }

    public function findByReviewReporter(int $reviewId, int $reporterId): ?ReviewReport
    {
        /** @var ReviewReport|null $report */
        $report = $this->model->where('review_id', $reviewId)
            ->where('reporter_id', $reporterId)
            ->first();

        return $report instanceof ReviewReport ? $report : null;
    }

    public function insert(ReviewReport $report): ReviewReport
    {
        $this->model->insert($report->toInsertRow());

        $reportId = (int) $this->model->getInsertID();

        if ($reportId <= 0) {
            // Failed inserts surface loudly (the ReportReview transaction
            // + race-translation path depends on this).
            throw new \RuntimeException('review_reports insert failed (constraint or driver error).');
        }

        $stored = $this->find($reportId);

        if ($stored === null) {
            throw new \RuntimeException(sprintf('Review report #%d was not readable after insert.', $reportId));
        }

        return $stored;
    }

    public function updateResolution(ReviewReport $report, ReviewReportStatus $expectedStatus): bool
    {
        // PM4-ENG-01: resolved reports are immutable — the READ status rides
        // the predicate, a second resolution writes nothing.
        $builder = $this->model->builder();
        $builder->where('status', $expectedStatus->value);

        $this->model->update((int) $report->id, $report->toResolutionRow());

        return db()->affectedRows() === 1;
    }

    public function listOpenQueue(int $page, int $perPage): array
    {
        return $this->model->builder()
            ->select(self::QUEUE_PROJECTION)
            ->where('review_reports.status', ReviewReportStatus::OPEN->value)
            ->join('reviews', 'reviews.id = review_reports.review_id', 'left')
            ->orderBy('review_reports.id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();
    }

    public function countOpenQueue(): int
    {
        return (int) $this->model->builder()
            ->where('status', ReviewReportStatus::OPEN->value)
            ->countAllResults();
    }

    public function listForReview(int $reviewId): array
    {
        return $this->model->builder()
            ->select('id, review_id, reporter_id, reason, details, status, moderation_reason, moderated_by, moderated_at, created_at')
            ->where('review_id', $reviewId)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();
    }
}
