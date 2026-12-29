<?php

declare(strict_types=1);

namespace Modules\Engagement\Infrastructure\Repositories;

use Modules\Engagement\Domain\Contracts\ReviewRepositoryInterface;
use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;
use Modules\Engagement\Infrastructure\Models\ReviewModel;

/**
 * CI4 implementation of the review repository (PRD §6.11; ENG-001/002).
 *
 * Reads use explicit column projections with deterministic ordering;
 * the public listing joins `users` for the reviewer display label only
 * (the License EntitlementQuery cross-module read pattern — explicit
 * columns, never SELECT *). Writes: insert (submission), updateContent
 * (owner edit window), updateModeration (decision transitions),
 * markDeleted (soft delete) — the moderation evidence row is never
 * removed.
 *
 * @covers ENG-001 ENG-002
 */
final class DatabaseReviewRepository implements ReviewRepositoryInterface
{
    /**
     * Public listing projection (review row + reviewer display label).
     * Moderation internals are deliberately absent (instruction §10).
     */
    private const PUBLIC_PROJECTION = 'reviews.id, reviews.product_id, reviews.buyer_id, reviews.rating, '
        . 'reviews.title, reviews.body, reviews.created_at, reviews.updated_at, '
        . 'users.username AS reviewer_label';

    /** Moderation-queue projection (full row + reviewer label). */
    private const QUEUE_PROJECTION = 'reviews.id, reviews.product_id, reviews.buyer_id, reviews.rating, '
        . 'reviews.title, reviews.body, reviews.status, reviews.moderation_reason, reviews.moderated_by, '
        . 'reviews.moderated_at, reviews.created_at, reviews.updated_at, reviews.deleted_at, '
        . 'users.username AS reviewer_label';

    public function __construct(
        private readonly ReviewModel $model,
    ) {
    }

    public function find(int $reviewId): ?Review
    {
        /** @var Review|null $review entity via model returnType + reconstruct() seam */
        $review = $this->model->find($reviewId);

        return $review instanceof Review ? $review : null;
    }

    public function findByBuyerProduct(int $buyerId, int $productId): ?Review
    {
        /** @var Review|null $review */
        $review = $this->model->where('buyer_id', $buyerId)
            ->where('product_id', $productId)
            ->first();

        return $review instanceof Review ? $review : null;
    }

    public function insert(Review $review): Review
    {
        $this->model->insert($review->toInsertRow());

        $reviewId = (int) $this->model->getInsertID();

        if ($reviewId <= 0) {
            // Failed inserts surface loudly (the SubmitReview transaction
            // + race-translation path depends on this).
            throw new \RuntimeException('reviews insert failed (constraint or driver error).');
        }

        $stored = $this->find($reviewId);

        if ($stored === null) {
            throw new \RuntimeException(sprintf('Review #%d was not readable after insert.', $reviewId));
        }

        return $stored;
    }

    public function updateContent(Review $review, ReviewStatus $expectedStatus): bool
    {
        // PM4-ENG-01 (PM-AUD-04): the owner-edit window rides the predicate,
        // not the stale read. The predicate rides the model's own (cached)
        // builder so the write keeps its field protection and timestamps.
        $builder = $this->model->builder();
        $builder->where('status', $expectedStatus->value)->where('deleted_at', null);

        $this->model->update((int) $review->id, $review->toContentUpdateRow());

        return db()->affectedRows() === 1;
    }

    public function updateModeration(Review $review, ReviewStatus $expectedStatus): bool
    {
        // PM4-ENG-01: the status AND the content the moderator read ride the
        // predicate — an owner edit landing between the read and the
        // decision (or another moderator's decision) refuses this write.
        $builder = $this->model->builder();
        $builder->where('status', $expectedStatus->value)
            ->where('deleted_at', null)
            ->where('rating', $review->rating)
            ->where('body', $review->body);

        if ($review->title === null) {
            $builder->where('title', null);
        } else {
            $builder->where('title', $review->title);
        }

        $this->model->update((int) $review->id, $review->toModerationRow());

        return db()->affectedRows() === 1;
    }

    public function markDeleted(int $reviewId, string $deletedAt): bool
    {
        $builder = $this->model->builder();
        $builder->where('deleted_at', null);

        $this->model->update($reviewId, ['deleted_at' => $deletedAt]);

        return db()->affectedRows() === 1;
    }

    public function listPublicForProduct(int $productId, int $page, int $perPage): array
    {
        return $this->model->builder()
            ->select(self::PUBLIC_PROJECTION)
            ->where('reviews.product_id', $productId)
            ->where('reviews.status', ReviewStatus::APPROVED->value)
            ->where('reviews.deleted_at', null)
            ->join('users', 'users.id = reviews.buyer_id', 'left')
            ->orderBy('reviews.id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();
    }

    public function countPublicForProduct(int $productId): int
    {
        return (int) $this->model->builder()
            ->where('product_id', $productId)
            ->where('status', ReviewStatus::APPROVED->value)
            ->where('deleted_at', null)
            ->countAllResults();
    }

    public function ratingCountsForProduct(int $productId): array
    {
        $rows = $this->model->builder()
            ->select('rating, COUNT(*) AS n')
            ->where('product_id', $productId)
            ->where('status', ReviewStatus::APPROVED->value)
            ->where('deleted_at', null)
            ->groupBy('rating')
            ->get()
            ->getResultArray();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(int) $row['rating']] = (int) $row['n'];
        }

        return $counts;
    }

    public function listForModeration(?array $statuses, int $page, int $perPage): array
    {
        $builder = $this->model->builder()
            ->select(self::QUEUE_PROJECTION)
            // Owner-withdrawn (soft-deleted) reviews are history, not an
            // actionable queue item (ADR-0026 §5).
            ->where('reviews.deleted_at', null)
            ->join('users', 'users.id = reviews.buyer_id', 'left');

        if ($statuses !== null && $statuses !== []) {
            $builder->whereIn('reviews.status', $statuses);
        }

        return $builder->orderBy('reviews.id', 'DESC')
            ->limit($perPage, ($page - 1) * $perPage)
            ->get()
            ->getResultArray();
    }

    public function countForModeration(?array $statuses): int
    {
        $builder = $this->model->builder()
            ->where('deleted_at', null);

        if ($statuses !== null && $statuses !== []) {
            $builder->whereIn('status', $statuses);
        }

        return (int) $builder->countAllResults();
    }
}
