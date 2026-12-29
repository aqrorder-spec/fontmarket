<?php

declare(strict_types=1);

namespace Tests\Support\Engagement;

use Modules\Engagement\Domain\Contracts\ReviewReportRepositoryInterface;
use Modules\Engagement\Domain\Entities\ReviewReport;
use Modules\Engagement\Domain\Enums\ReviewReportStatus;

/**
 * In-memory persistence fake for the Engagement module unit lane: full
 * review-report repository surface over one array. The unique
 * (review, reporter) duplicate policy is enforced HERE too (ADR-0026 §6).
 */
final class InMemoryReviewReportRepository implements ReviewReportRepositoryInterface
{
    /** @var list<array<string, mixed>> report rows (id sequential from 1) */
    public array $rows = [];

    private int $nextId = 1;

    public function find(int $reportId): ?ReviewReport
    {
        foreach ($this->rows as $row) {
            if ((int) $row['id'] === $reportId) {
                return ReviewReport::fromRow($row);
            }
        }

        return null;
    }

    public function findByReviewReporter(int $reviewId, int $reporterId): ?ReviewReport
    {
        foreach ($this->rows as $row) {
            if ((int) $row['review_id'] === $reviewId && (int) $row['reporter_id'] === $reporterId) {
                return ReviewReport::fromRow($row);
            }
        }

        return null;
    }

    public function insert(ReviewReport $report): ReviewReport
    {
        if ($this->findByReviewReporter($report->reviewId, $report->reporterId) !== null) {
            // Mirror the UNIQUE(review_id, reporter_id) constraint failure.
            throw new \RuntimeException('review_reports insert failed (constraint or driver error).');
        }

        $row           = $report->toInsertRow();
        $row['id']     = $this->nextId++;
        $row['created_at'] = '2026-12-23 10:00:00';
        $row['updated_at'] = '2026-12-23 10:00:00';

        $this->rows[] = $row;

        return ReviewReport::fromRow($row);
    }

    /** PM4-ENG-01: the READ status rides the predicate; false = already resolved, nothing written. */
    public function updateResolution(ReviewReport $report, ReviewReportStatus $expectedStatus): bool
    {
        foreach ($this->rows as $index => $row) {
            if ((int) $row['id'] === (int) $report->id) {
                if (($row['status'] ?? '') !== $expectedStatus->value) {
                    return false;
                }

                $this->rows[$index] = array_merge($row, $report->toResolutionRow(), [
                    'updated_at' => '2026-12-23 11:00:00',
                ]);

                return true;
            }
        }

        return false;
    }

    public function listOpenQueue(int $page, int $perPage): array
    {
        $matching = [];

        foreach ($this->rows as $row) {
            if (($row['status'] ?? '') === ReviewReportStatus::OPEN->value) {
                $matching[] = $row;
            }
        }

        return array_slice(array_reverse($matching), ($page - 1) * $perPage, $perPage);
    }

    public function countOpenQueue(): int
    {
        return count($this->listOpenQueue(1, PHP_INT_MAX));
    }

    public function listForReview(int $reviewId): array
    {
        $matching = [];

        foreach ($this->rows as $row) {
            if ((int) $row['review_id'] === $reviewId) {
                $matching[] = $row;
            }
        }

        return $matching;
    }
}
