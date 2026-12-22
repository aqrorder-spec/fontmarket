<?php

declare(strict_types=1);

namespace Modules\Engagement\Application\Contracts;

use Common\Pagination\PageRequest;
use Common\Pagination\PageResult;
use Modules\Engagement\Application\DTO\RatingSummary;
use Modules\Engagement\Application\DTO\ReviewView;

/**
 * Review read contract (ENG read side; PRD §8.3 explicit query seams).
 *
 * Public lanes return ONLY eligible public statuses — suspended,
 * deleted and pending-moderation reviews never surface, and moderation
 * internals (reasons, moderator ids) or reporter identity are never
 * part of the public projection (PRD §6.11, instruction §10).
 *
 * @covers ENG-001
 */
interface ReviewQueryInterface
{
    /**
     * Public listing for one product (approved + non-deleted only).
     *
     * @return PageResult<ReviewView>
     */
    public function listPublicForProduct(int $productId, PageRequest $page): PageResult;

    /**
     * Rating summary over one product's public reviews (computed —
     * ADR-0026 §8, never materialized).
     */
    public function ratingSummary(int $productId): RatingSummary;

    /**
     * The buyer's OWN review of a product (any status — the edit/delete
     * surface for its owner; never other buyers' rows).
     *
     * @return array<string, mixed>|null ViewModel-safe own-review payload
     */
    public function findOwnReview(int $buyerId, int $productId): ?array;

    /**
     * Product id of a review (redirect-target resolution; null when the
     * row is gone).
     */
    public function productIdOf(int $reviewId): ?int;
}
