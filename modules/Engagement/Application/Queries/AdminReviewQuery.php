<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Queries;

use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Entities\ReviewReport;

/**
 * Moderation read side (PRD v2.11 ENG; ADR-0026): the admin queue, the
 * per-review detail (full moderation evidence) and the report queue.
 *
 * Orchestration only — SQL lives in the repositories
 * (NoRawDbCallsInApplicationQueriesTest layering floor). The queue
 * carries moderation internals (status, reasons) — these projections
 * are for the permission-gated admin surface ONLY, never the public
 * review listing (ReviewQuery owns that lane).
 *
 * @covers ENG-002 ENG-003
 */
final class AdminReviewQuery
{
    public function __construct(
        private readonly ReviewRepositoryInterface $reviews,
        private readonly ReviewReportRepositoryInterface $reports,
    ) {
    }

    /**
     * Moderation queue: newest non-deleted reviews, status-filterable.
     *
     * @param list<string>|null $statuses
     *
     * @return list<array<string, mixed>> queue rows (moderation evidence included)
     */
    public function queue(?array $statuses, int $page, int $perPage): array
    {
        return $this->reviews->listForModeration($statuses, $page, $perPage);
    }

    /** PM4-ENG-03: the queue's row count — the pager's denominator. @param list<string>|null $statuses */
    public function countQueue(?array $statuses): int
    {
        return $this->reviews->countForModeration($statuses);
    }

    /** The full review row (evidence view — resolves soft-deleted rows too). */
    public function detail(int $reviewId): ?Review
    {
        return $this->reviews->find($reviewId);
    }

    /**
     * Open report queue: newest open reports joined with review context.
     *
     * @return list<array<string, mixed>>
     */
    public function openReportQueue(int $page, int $perPage): array
    {
        return $this->reports->listOpenQueue($page, $perPage);
    }

    /** PM4-ENG-03: the open-report count — the pager's denominator. */
    public function countOpenReports(): int
    {
        return $this->reports->countOpenQueue();
    }

    /**
     * Reports attached to one review (evidence view).
     *
     * @return list<array<string, mixed>>
     */
    public function reportsForReview(int $reviewId): array
    {
        return $this->reports->listForReview($reviewId);
    }

    /** Single report lookup (resolution form target). */
    public function report(int $reportId): ?ReviewReport
    {
        return $this->reports->find($reportId);
    }
}
