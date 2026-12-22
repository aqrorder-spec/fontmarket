<?php

declare(strict_types=1);

namespace Tests\Support\Engagement;

use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;

/**
 * In-memory persistence fake for the Engagement module unit lane: full
 * review repository surface over one array. The unique (buyer, product)
 * duplicate policy is enforced HERE too, so the in-memory lane exercises
 * the same conflict path the SQLite/MySQL constraint produces
 * (ADR-0026 §4).
 *
 * Deliberately NOT final: the SubmitReview race lane subclasses it to
 * interleave a "concurrent insert" between the advisory pre-check and
 * the failed insert (the constraint-race translation path).
 */
class InMemoryReviewRepository implements ReviewRepositoryInterface
{
    /** @var list<array<string, mixed>> review rows (id sequential from 1) */
    public array $rows = [];

    private int $nextId = 1;

    public function find(int $reviewId): ?Review
    {
        foreach ($this->rows as $row) {
            if ((int) $row['id'] === $reviewId) {
                return Review::fromRow($row);
            }
        }

        return null;
    }

    public function findByBuyerProduct(int $buyerId, int $productId): ?Review
    {
        foreach ($this->rows as $row) {
            if ((int) $row['buyer_id'] === $buyerId && (int) $row['product_id'] === $productId) {
                return Review::fromRow($row);
            }
        }

        return null;
    }

    public function insert(Review $review): Review
    {
        if ($this->findByBuyerProduct($review->buyerId, $review->productId) !== null) {
            // Mirror the UNIQUE(buyer_id, product_id) constraint failure.
            throw new \RuntimeException('reviews insert failed (constraint or driver error).');
        }

        $row           = $review->toInsertRow();
        $row['id']     = $this->nextId++;
        $row['created_at'] = '2026-12-23 10:00:00';
        $row['updated_at'] = '2026-12-23 10:00:00';

        $this->rows[] = $row;

        return Review::fromRow($row);
    }

    public function updateContent(Review $review): void
    {
        $this->replaceRow((int) $review->id, $review->toContentUpdateRow());
    }

    public function updateModeration(Review $review): void
    {
        $this->replaceRow((int) $review->id, $review->toModerationRow());
    }

    public function markDeleted(int $reviewId, string $deletedAt): void
    {
        $this->replaceRow($reviewId, ['deleted_at' => $deletedAt]);
    }

    public function listPublicForProduct(int $productId, int $page, int $perPage): array
    {
        $matching = [];

        foreach ($this->rows as $row) {
            if ((int) $row['product_id'] === $productId
                && ($row['status'] ?? '') === ReviewStatus::APPROVED->value
                && ($row['deleted_at'] ?? null) === null) {
                $matching[] = $row + ['reviewer_label' => 'fixture_buyer'];
            }
        }

        return array_slice(array_reverse($matching), ($page - 1) * $perPage, $perPage);
    }

    public function countPublicForProduct(int $productId): int
    {
        return count($this->listPublicForProduct($productId, 1, PHP_INT_MAX));
    }

    public function ratingCountsForProduct(int $productId): array
    {
        $counts = [];

        foreach ($this->rows as $row) {
            if ((int) $row['product_id'] === $productId
                && ($row['status'] ?? '') === ReviewStatus::APPROVED->value
                && ($row['deleted_at'] ?? null) === null) {
                $rating = (int) $row['rating'];
                $counts[$rating] = ($counts[$rating] ?? 0) + 1;
            }
        }

        return $counts;
    }

    public function listForModeration(?array $statuses, int $page, int $perPage): array
    {
        $matching = [];

        foreach ($this->rows as $row) {
            if (($row['deleted_at'] ?? null) !== null) {
                continue;
            }

            if ($statuses !== null && $statuses !== [] && ! in_array($row['status'] ?? '', $statuses, true)) {
                continue;
            }

            $matching[] = $row + ['reviewer_label' => 'fixture_buyer'];
        }

        return array_slice(array_reverse($matching), ($page - 1) * $perPage, $perPage);
    }

    public function countForModeration(?array $statuses): int
    {
        return count($this->listForModeration($statuses, 1, PHP_INT_MAX));
    }

    /**
     * @param array<string, mixed> $patch
     */
    private function replaceRow(int $reviewId, array $patch): void
    {
        foreach ($this->rows as $index => $row) {
            if ((int) $row['id'] === $reviewId) {
                $this->rows[$index] = array_merge($row, $patch, ['updated_at' => '2026-12-23 11:00:00']);

                return;
            }
        }
    }
}
