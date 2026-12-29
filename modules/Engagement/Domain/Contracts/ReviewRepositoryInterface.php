<?php

declare(strict_types=1);

namespace Modules\Engagement\Domain\Contracts;

use Modules\Engagement\Domain\Entities\Review;
use Modules\Engagement\Domain\Enums\ReviewStatus;

/**
 * Review persistence contract (PRD §6.11; `reviews`).
 *
 * Implementations: Modules\Engagement\Infrastructure\Repositories\
 * DatabaseReviewRepository (CI4); unit lanes bind the in-memory fake
 * (Tests\Support\Engagement\InMemoryReviewRepository).
 *
 * @covers ENG-001 ENG-002
 */
interface ReviewRepositoryInterface
{
    public function find(int $reviewId): ?Review;

    /**
     * Duplicate-check advisory read (ADR-0026 §4: the UNIQUE(buyer_id,
     * product_id) constraint is the enforcement floor — this lookup only
     * fails fast on the common path; races surface as insert conflicts
     * the caller translates to DuplicateReview).
     */
    public function findByBuyerProduct(int $buyerId, int $productId): ?Review;

    public function insert(Review $review): Review;

    /**
     * Owner content update (UpdateOwnReview — content columns only).
     *
     * PM4-ENG-01: a CONDITIONAL write — the row must still carry the READ
     * status and be undeleted. false = the review moved on (or was
     * deleted) since the read: nothing was written.
     */
    public function updateContent(Review $review, ReviewStatus $expectedStatus): bool;

    /**
     * Moderation transition row (ModerateReview — status/reason/actor/
     * timestamp columns; the row is never deleted).
     *
     * PM4-ENG-01: a CONDITIONAL write — the row must still carry the READ
     * status, be undeleted, AND hold exactly the content the moderator read
     * (an owner edit landing between the read and the decision refuses the
     * decision: nobody approves what they did not read). false = nothing
     * was written.
     */
    public function updateModeration(Review $review, ReviewStatus $expectedStatus): bool;

    /**
     * Soft-delete marker (DeleteOwnReview — sets deleted_at; the row and
     * its moderation evidence are preserved).
     *
     * PM4-ENG-01: false when the row was already deleted — nothing written.
     */
    public function markDeleted(int $reviewId, string $deletedAt): bool;

    /**
     * Public listing page for one product (PRD §6.11: approved and
     * non-deleted only; deterministic ordering, bounded page).
     *
     * @return list<array<string, mixed>> joined review rows (reviewer label included)
     */
    public function listPublicForProduct(int $productId, int $page, int $perPage): array;

    /** Total public reviews for one product (pagination envelope). */
    public function countPublicForProduct(int $productId): int;

    /**
     * Rating aggregate inputs: rating => count over the public review
     * rows of one product (ADR-0026 §8 — computed, never materialized).
     *
     * @return array<int, int>
     */
    public function ratingCountsForProduct(int $productId): array;

    /**
     * Moderation queue listing (admin surface): filtered by status when
     * given, newest first, bounded.
     *
     * @param list<string>|null $statuses
     *
     * @return list<array<string, mixed>> joined review rows
     */
    public function listForModeration(?array $statuses, int $page, int $perPage): array;

    /** Moderation queue total (pagination envelope). */
    public function countForModeration(?array $statuses): int;
}
