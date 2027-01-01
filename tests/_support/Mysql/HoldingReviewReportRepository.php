<?php

declare(strict_types=1);

namespace Tests\Support\Mysql;

use DateTimeImmutable;
use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Entities\ReviewReport;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;

/**
 * PM-RIDER-03 (PM4-COV-01 f): a read-holding decorator over the REAL
 * review-report repository — the deterministic race coordinator for the
 * review_reports UNIQUE(review_id, reporter_id) lane (the
 * HoldingReviewRepository pattern). After the configured read answers,
 * the child announces its OWN marker and waits for its PEER's marker, so
 * both writers provably hold the same FREE pre-check answer before
 * either writes:
 *
 *   findByReviewReporter — ReportReview's advisory duplicate pre-check
 *                          (hold only on the FREE answer).
 */
final class HoldingReviewReportRepository implements ReviewReportRepositoryInterface
{
    public function __construct(
        private readonly ReviewReportRepositoryInterface $inner,
        private readonly string $ownMarker,
        private readonly string $peerMarker,
        private readonly int $holdMs = 10_000,
    ) {
    }

    public function find(int $reportId): ?ReviewReport
    {
        return $this->inner->find($reportId);
    }

    public function findByReviewReporter(int $reviewId, int $reporterId): ?ReviewReport
    {
        $row = $this->inner->findByReviewReporter($reviewId, $reporterId);

        if ($row === null) {
            $this->hold();
        }

        return $row;
    }

    public function insert(ReviewReport $report): ReviewReport
    {
        return $this->inner->insert($report);
    }

    public function updateResolution(ReviewReport $report, ReviewReportStatus $expectedStatus): bool
    {
        return $this->inner->updateResolution($report, $expectedStatus);
    }

    public function listOpenQueue(int $page, int $perPage): array
    {
        return $this->inner->listOpenQueue($page, $perPage);
    }

    public function countOpenQueue(): int
    {
        return $this->inner->countOpenQueue();
    }

    public function listForReview(int $reviewId): array
    {
        return $this->inner->listForReview($reviewId);
    }

    private function hold(): void
    {
        touch($this->ownMarker);

        $deadline = microtime(true) + $this->holdMs / 1000;

        while (! file_exists($this->peerMarker) && microtime(true) < $deadline) {
            clearstatcache();
            usleep(20_000);
        }
    }
}
