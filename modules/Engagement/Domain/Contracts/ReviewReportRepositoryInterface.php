<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Contracts;

use Modules\Engagement\Domain\Entities\ReviewReport;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;

/**
 * Review-report persistence contract (PRD §6.11; `review_reports`).
 *
 * Implementations: Modules\Engagement\Infrastructure\Repositories\
 * DatabaseReviewReportRepository (CI4); unit lanes bind the in-memory
 * fake (Tests\Support\Engagement\InMemoryReviewReportRepository).
 *
 * @covers ENG-003
 */
interface ReviewReportRepositoryInterface
{
    public function find(int $reportId): ?ReviewReport;

    /**
     * Duplicate-check advisory read (ADR-0026 §6: UNIQUE(review_id,
     * reporter_id) is the enforcement floor; this lookup only fails fast
     * on the common path).
     */
    public function findByReviewReporter(int $reviewId, int $reporterId): ?ReviewReport;

    public function insert(ReviewReport $report): ReviewReport;

    /**
     * Moderator resolution row (ModerateReviewReport — status/reason/
     * actor/timestamp columns; resolved reports are immutable history).
     *
     * PM4-ENG-01: a CONDITIONAL write — the report must still be in the
     * READ status. false = it was already resolved: nothing written.
     */
    public function updateResolution(ReviewReport $report, ReviewReportStatus $expectedStatus): bool;

    /**
     * Moderation queue: open reports joined with their review rows,
     * newest first, bounded (admin surface).
     *
     * @return list<array<string, mixed>> joined report+review rows
     */
    public function listOpenQueue(int $page, int $perPage): array;

    /** Open-queue total (pagination envelope). */
    public function countOpenQueue(): int;

    /**
     * Report rows attached to one review (admin review detail page —
     * the per-review moderation evidence view).
     *
     * @return list<array<string, mixed>> report rows
     */
    public function listForReview(int $reviewId): array;
}
